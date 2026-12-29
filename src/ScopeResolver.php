<?php

namespace Anooserve\BetterContext;

use Laravel\Ai\Contracts\RemembersConversations;
use Laravel\Ai\Models\Conversation;
use Laravel\Ai\PendingStep;
use Throwable;

/**
 * Resolve the tag scope for a step.
 *
 * PendingStep carries no conversation ID, but its options carry the
 * agent. A conversation ID is only set on the agent after a turn
 * completes, so keying on it orphans turn 1's tags. The participant,
 * by contrast, is set before the first prompt (forUser/forParticipant)
 * and is stable for the whole conversation, so it wins. Conversation
 * ID is used only when there is no participant (continue() without
 * an `as`); otherwise the per-run invocation ID.
 */
class ScopeResolver
{
    public function resolve(PendingStep $step): string
    {
        $agent = $step->options?->agent;

        if ($agent instanceof RemembersConversations) {
            $participant = $agent->conversationParticipant();

            if ($participant !== null) {
                try {
                    return 'participant:'.$agent::class.':'
                        .Conversation::participantType($participant)
                        .':'.Conversation::participantKey($participant);
                } catch (Throwable) {
                    // Participant without an id/morph key: fall through.
                }
            }

            if (($conversationId = $agent->currentConversation()) !== null) {
                return 'conversation:'.$agent::class.":{$conversationId}";
            }
        }

        return $step->invocationId ?? 'default';
    }
}
