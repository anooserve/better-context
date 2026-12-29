<?php

namespace Anooserve\BetterContext;

use Laravel\Ai\Messages\AssistantMessage;
use Laravel\Ai\Messages\Message;
use Laravel\Ai\Messages\UserMessage;

/**
 * Assign stable §N§ tags to user/assistant text on a copy of the step's
 * messages. Originals are persisted; the input array is never mutated
 * (new Message instances are created instead).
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
        $out = [];

        foreach (array_values($messages) as $ordinal => $message) {
            $out[] = match (true) {
                $message instanceof UserMessage => $this->tagText($message, 'user', $ordinal, $scope),
                $message instanceof AssistantMessage => $this->tagText($message, 'assistant', $ordinal, $scope),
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

        $fingerprint = Store::fingerprint($clean);
        $existing = $this->store->findTag($scope, $ordinal, 'text');

        if ($existing && $existing->fingerprint === $fingerprint) {
            $tagNumber = (int) $existing->id;
        } else {
            $tagNumber = $this->store->insertTag($scope, $ordinal, 'text', $kind, $fingerprint, $clean);
        }

        return match (true) {
            $message instanceof UserMessage => new UserMessage("§{$tagNumber}§ {$clean}", $message->attachments),
            $message instanceof AssistantMessage => new AssistantMessage(
                "§{$tagNumber}§ {$clean}",
                $message->toolCalls,
                $message->replayBlocks,
                $message->replayBlocksProvider,
            ),
            default => $message,
        };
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
