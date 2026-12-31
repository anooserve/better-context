<?php

namespace Anooserve\BetterContext;

/**
 * Context-management guidance for agents using the BetterContext trait.
 *
 * Merge it into the agent's instructions() so the agent manages its own
 * context proactively instead of being told how the tools work:
 *
 *     public function instructions(): string
 *     {
 *         return 'You are a helpful support agent.'.Instructions::text();
 *     }
 */
final class Instructions
{
    public static function text(): string
    {
        return <<<'TXT'

Context management:
- Treat your context window as a budget. Aim to stay under ~25-30% of it on
  ordinary work; above ~50%, drop now, not later.
- Check Status, then drop, after every completed step. Batch drops into one
  Reduce call; prefer arc:N for whole investigation batches.
- Be aggressive with tool results — they are the bulk. Once the conclusion
  is recorded (in your reply, a file, or a durable store), drop the original.
- Drop in decay order: oldest first, tool results before text, text last.
  History should fade gracefully, not fall off a cliff.
- Record before you drop. The conclusion must live somewhere durable before
  the evidence is dropped; if you cannot state it in one line, do not drop yet.
- Search and Expand before re-fetching. The original is recoverable verbatim
  and costs far less than a fresh tool call.
- Drop early, drop often. A wrong drop is recoverable with one Expand call;
  a full window that degrades reasoning is not. When in doubt, drop.
- Never drop recent work or anything you may need to quote exactly.
- If you drop a turn where you decided to do something later, record the
  intention somewhere durable — dropped intentions are lost intentions.
TXT;
    }
}
