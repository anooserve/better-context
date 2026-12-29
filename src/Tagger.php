<?php

namespace Anooserve\BetterContext;

use Laravel\Ai\Messages\AssistantMessage;
use Laravel\Ai\Messages\Message;
use Laravel\Ai\Messages\MessageRole;
use Laravel\Ai\Messages\ToolResultMessage;
use Laravel\Ai\Messages\UserMessage;
use Laravel\Ai\Responses\Data\ToolResult;

/**
 * Assign stable §N§ tags on a copy of the step's messages. Originals are
 * persisted; inputs are never mutated (new instances are created).
 *
 * User/assistant text is prefixed in place. Tool results are tagged by
 * replacing the result with the marked string form of ToolResult::text()
 * — the gateway sends text() anyway, so the provider sees the same
 * payload plus a marker.
 *
 * The conversation store rebuilds user turns as generic Message
 * instances (role 'user'), not UserMessage, so those are tagged too
 * and promoted to UserMessage/AssistantMessage on the step copy.
 */
class Tagger
{
    public function __construct(protected Store $store) {}

    /**
     * @param  Message[]  $messages
     * @return Message[]
     */
    public function tag(array $messages, string $scope): array
    {
        $messages = array_values($messages);

        // Tool-arc linkage: tool_call id -> ordinal of the assistant
        // message that issued it (the arc head).
        $callerOrdinal = [];
        foreach ($messages as $ordinal => $message) {
            if ($message instanceof AssistantMessage) {
                foreach ($message->toolCalls as $call) {
                    $callerOrdinal[$call->id] = $ordinal;
                }
            }
        }

        $out = [];
        foreach ($messages as $ordinal => $message) {
            $out[] = match (true) {
                $message instanceof UserMessage || ($message instanceof Message && $message->role === MessageRole::User) => $this->tagText($message, 'user', $ordinal, $scope),
                $message instanceof AssistantMessage || ($message instanceof Message && $message->role === MessageRole::Assistant) => $this->tagText($message, 'assistant', $ordinal, $scope),
                $message instanceof ToolResultMessage => $this->tagToolResults($message, $ordinal, $scope, $callerOrdinal),
                default => $message,
            };
        }

        return $out;
    }

    protected function tagText(Message $message, string $kind, int $ordinal, string $scope): Message
    {
        $clean = self::stripTagPrefix((string) $message->content);

        if ($clean === '') {
            return $message;
        }

        $tagNumber = $this->resolveTag($scope, $ordinal, 'text', $kind, $clean);

        return match ($kind) {
            'user' => new UserMessage("§{$tagNumber}§ {$clean}", $message instanceof UserMessage ? $message->attachments : []),
            default => new AssistantMessage(
                "§{$tagNumber}§ {$clean}",
                $message instanceof AssistantMessage ? $message->toolCalls : null,
                $message instanceof AssistantMessage ? $message->replayBlocks : [],
                $message instanceof AssistantMessage ? $message->replayBlocksProvider : null,
            ),
        };
    }

    protected function tagToolResults(ToolResultMessage $message, int $ordinal, string $scope, array $callerOrdinal): ToolResultMessage
    {
        $results = [];
        foreach ($message->toolResults->values() as $index => $result) {
            $clean = self::stripTagPrefix($result->text());
            $part = "tool:{$index}";

            if ($clean === '') {
                $results[] = $result;

                continue;
            }

            $tagNumber = $this->resolveTag(
                $scope, $ordinal, $part, 'tool', $clean,
                $result->id, $callerOrdinal[$result->id] ?? null,
            );

            $results[] = new ToolResult(
                id: $result->id,
                name: $result->name,
                arguments: $result->arguments,
                result: "§{$tagNumber}§ {$clean}",
                resultId: $result->resultId,
                denied: $result->denied,
                failed: $result->failed,
            );
        }

        return new ToolResultMessage(collect($results));
    }

    protected function resolveTag(
        string $scope, int $ordinal, string $part, string $kind, string $clean,
        ?string $toolCallId = null, ?int $arcOrdinal = null,
    ): int {
        $fingerprint = Store::fingerprint($clean);
        $existing = $this->store->findTag($scope, $ordinal, $part, $fingerprint);

        if ($existing && $existing->fingerprint === $fingerprint) {
            if ($toolCallId !== null && ($existing->tool_call_id === null || $existing->arc_ordinal === null)) {
                $this->store->setTagArc($scope, (int) $existing->id, $toolCallId, $arcOrdinal);
            }

            return (int) $existing->id;
        }

        return $this->store->insertTag($scope, $ordinal, $part, $kind, $fingerprint, $clean, $toolCallId, $arcOrdinal);
    }

    public static function stripTagPrefix(string $value): string
    {
        for ($i = 0; $i < 8; $i++) {
            $prev = $value;
            $value = (string) preg_replace('/^\s*§\d+§\s*/', '', $value);
            $value = (string) preg_replace('/^\s*§\d+\s*/', '', $value); // dangling-open guard

            if ($value === $prev) {
                break;
            }
        }

        return $value;
    }

    /** Remove any §N§ markers from model output before it reaches a user. */
    public static function stripAllMarkers(string $value): string
    {
        return (string) preg_replace('/§\d+§\s?/', '', $value);
    }
}
