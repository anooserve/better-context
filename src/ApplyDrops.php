<?php

namespace Anooserve\BetterContext;

use Laravel\Ai\Messages\AssistantMessage;
use Laravel\Ai\Messages\Message;
use Laravel\Ai\Messages\MessageRole;
use Laravel\Ai\Messages\ToolResultMessage;
use Laravel\Ai\Messages\UserMessage;
use Laravel\Ai\Responses\Data\ToolResult;

/**
 * Apply pending drops to a tagged step copy. Drop modes are decided once,
 * persisted, and replayed byte-identically. The newest
 * protected_messages messages (and protected_tokens when set) are held,
 * as is assistant text beside replay blocks (signed reasoning).
 *
 * Modes: text -> placeholder; tool -> skeleton_real (recent, small
 * arguments: keep the call, stub the result) or full (remove the whole
 * ToolResult; an emptied ToolResultMessage is removed too). Arc drops
 * force full.
 */
class ApplyDrops
{
    public function __construct(
        protected Store $store,
        protected int $protectedMessages = 6,
        protected ?int $protectedTokens = null,
        protected int $skeletonWindow = 20,
        protected int $skeletonMaxInputBytes = 1024,
    ) {}

    /**
     * @param  Message[]  $messages  tagged copy from Tagger
     * @return Message[]
     */
    public function apply(array $messages, string $scope): array
    {
        $messages = array_values($messages);
        $lookup = []; // [ordinal][part] => tag id
        foreach ($messages as $ordinal => $message) {
            if (self::isTextMessage($message)) {
                $row = $this->store->findTag($scope, $ordinal, 'text', Store::fingerprint(Tagger::stripTagPrefix((string) $message->content)));
                if ($row) {
                    $lookup[$ordinal]['text'] = (int) $row->id;
                }
            } elseif ($message instanceof ToolResultMessage) {
                foreach ($message->toolResults->values() as $index => $result) {
                    $row = $this->store->findTag($scope, $ordinal, "tool:{$index}", Store::fingerprint(Tagger::stripTagPrefix($result->text())));
                    if ($row) {
                        $lookup[$ordinal]["tool:{$index}"] = (int) $row->id;
                    }
                }
            }
        }

        $pending = array_flip($this->store->pendingDrops($scope));
        $forceFull = array_flip($this->store->pendingForceFull($scope));
        $protected = $this->protectedTagIds($messages, $lookup);

        $modes = [];
        foreach ($lookup as $ordinal => $parts) {
            foreach ($parts as $part => $tagId) {
                $row = $this->store->getTagById($scope, $tagId);
                if ($row === null || $row->status === 'dropped' && $row->drop_mode) {
                    if ($row && $row->status === 'dropped') {
                        $modes[$tagId] = $row->drop_mode;
                    }

                    continue;
                }
                if (! isset($pending[$tagId]) || isset($protected[$tagId])) {
                    continue;
                }

                $modes[$tagId] = $row->kind === 'tool' && isset($forceFull[$tagId])
                    ? 'full'
                    : ($row->kind === 'tool'
                        ? $this->decideToolMode($messages, $tagId, $lookup)
                        : 'placeholder');

                $this->store->setTagDropped($scope, $tagId, $modes[$tagId]);
                $this->store->removePendingOp($scope, $tagId);
            }
        }

        return $this->render($messages, $lookup, $modes);
    }

    /** @return array<int, true> */
    protected function protectedTagIds(array $messages, array $lookup): array
    {
        $protected = [];
        $spent = 0;
        $count = 0;

        for ($ordinal = count($messages) - 1; $ordinal >= 0; $ordinal--) {
            $message = $messages[$ordinal];
            if ($count >= $this->protectedMessages) {
                break;
            }
            $spent += $this->messageMass($message);
            if ($this->protectedTokens !== null && $spent > $this->protectedTokens && $protected) {
                break;
            }
            $count++;
            foreach ($lookup[$ordinal] ?? [] as $tagId) {
                $protected[$tagId] = true;
            }
        }

        // Reasoning-adjacent assistant text is never dropped, wherever it
        // sits: signed replay blocks must survive byte-identically.
        foreach ($messages as $ordinal => $message) {
            if ($message instanceof AssistantMessage && ! empty($message->replayBlocks) && isset($lookup[$ordinal]['text'])) {
                $protected[$lookup[$ordinal]['text']] = true;
            }
        }

        return $protected;
    }

    protected function messageMass(Message $message): int
    {
        $text = match (true) {
            self::isTextMessage($message) => (string) $message->content,
            $message instanceof ToolResultMessage => $message->toolResults->map->text()->implode("\n"),
            default => '',
        };

        return max(1, intdiv(strlen(Tagger::stripTagPrefix($text)), 4));
    }

    protected function decideToolMode(array $messages, int $tagId, array $lookup): string
    {
        // Age = number of tool calls after this one in the request.
        $positions = [];
        foreach ($messages as $message) {
            if ($message instanceof AssistantMessage) {
                foreach ($message->toolCalls as $call) {
                    $positions[] = $call->id;
                }
            }
        }

        foreach ($messages as $ordinal => $message) {
            if (! $message instanceof ToolResultMessage) {
                continue;
            }
            foreach ($message->toolResults->values() as $index => $result) {
                if (($lookup[$ordinal]["tool:{$index}"] ?? null) === $tagId) {
                    $position = array_search($result->id, $positions, true);
                    if ($position === false) {
                        return 'full';
                    }
                    $age = count($positions) - 1 - $position;
                    if ($age >= $this->skeletonWindow) {
                        return 'full';
                    }

                    return strlen(json_encode($result->arguments)) <= $this->skeletonMaxInputBytes
                        ? 'skeleton_real'
                        : 'full';
                }
            }
        }

        return 'full';
    }

    /**
     * @param  Message[]  $messages
     * @return Message[]
     */
    protected function render(array $messages, array $lookup, array $modes): array
    {
        $out = [];

        foreach ($messages as $ordinal => $message) {
            if (self::isTextMessage($message)
                && ($modes[$lookup[$ordinal]['text'] ?? -1] ?? null) === 'placeholder') {
                $out[] = $message->role === MessageRole::User
                    ? new UserMessage(
                        $this->placeholder($lookup[$ordinal]['text']),
                        $message instanceof UserMessage ? $message->attachments : [],
                    )
                    : new AssistantMessage(
                        $this->placeholder($lookup[$ordinal]['text']),
                        $message instanceof AssistantMessage ? $message->toolCalls : null,
                        $message instanceof AssistantMessage ? $message->replayBlocks : [],
                        $message instanceof AssistantMessage ? $message->replayBlocksProvider : null,
                    );

                continue;
            }

            if ($message instanceof ToolResultMessage) {
                $kept = [];
                foreach ($message->toolResults->values() as $index => $result) {
                    $mode = $modes[$lookup[$ordinal]["tool:{$index}"] ?? -1] ?? null;
                    if ($mode === 'full') {
                        continue;
                    }
                    $kept[] = $mode === 'skeleton_real'
                        ? new ToolResult(
                            id: $result->id, name: $result->name, arguments: $result->arguments,
                            result: $this->placeholder($lookup[$ordinal]["tool:{$index}"]),
                            resultId: $result->resultId, denied: $result->denied,
                            failed: $result->failed,
                        )
                        : $result;
                }
                if ($kept !== []) {
                    $out[] = new ToolResultMessage(collect($kept));
                }

                continue;
            }

            $out[] = $message;
        }

        return $out;
    }

    /** Text messages, including generic Message instances from the conversation store. */
    protected static function isTextMessage(Message $message): bool
    {
        return $message instanceof UserMessage
            || $message instanceof AssistantMessage
            || $message->role === MessageRole::User
            || $message->role === MessageRole::Assistant;
    }

    protected function placeholder(int $tagId): string
    {
        return "[dropped §{$tagId}§]";
    }
}
