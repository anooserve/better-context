# better-context

**[☕ Support this project on Ko-fi →](https://ko-fi.com/andrewdowney)**

Tag-and-drop context reduction for [Laravel AI SDK](https://laravel.com/docs/ai) agents.

Each user, assistant, and tool-result message sent to the model is prefixed
with a stable `§N§` tag on the step copy only (stored history is never
touched). Originals are persisted, so the agent can later ask to drop
stale items — they become placeholders or are removed from subsequent
steps — or expand a tag to recover its original text.

## Install

```bash
composer require anooserve/better-context
php artisan migrate
```

Publish the config if you want to change the defaults:

```bash
php artisan vendor:publish --tag=better-context-config
```

## Usage

```php
use Anooserve\BetterContext\BetterContext;
use Laravel\Ai\Concerns\RemembersConversations;
use Laravel\Ai\Contracts\Agent;
use Laravel\Ai\Contracts\HasMiddleware;
use Laravel\Ai\Contracts\HasTools;
use Laravel\Ai\Contracts\RemembersConversations as RemembersConversationsContract;
use Laravel\Ai\Promptable;

class SupportAgent implements Agent, HasMiddleware, HasTools, RemembersConversationsContract
{
    use Promptable, RemembersConversations, BetterContext;

    public function instructions(): string
    {
        return 'You are a helpful support agent.';
    }
}
```

The trait registers the `TagAndDrop` middleware and four tools:

| Tool | Purpose |
|---|---|
| `Reduce` | Queue tagged items for dropping: `"3-5"`, `"1,2,9"`, or `arc:N` for every tool result issued by the arc containing tag N |
| `Expand` | Recover the original content of a tag by number |
| `Search` | Substring-search tagged history (including dropped items) |
| `Status` | Pending drops and tag counts for this conversation |

Drops are queue-only: a drop takes effect on the next step rebuild, never
mid-response.

## Context management

Tools alone do not teach an agent *when* to drop. Merge the shipped
guidance into the agent's `instructions()` so every agent using the trait
manages its context proactively:

```php
use Anooserve\BetterContext\Instructions;

public function instructions(): string
{
    return 'You are a helpful support agent.'.Instructions::text();
}
```

The guidance covers the habits that matter: check `Status` and drop after
every completed step, be aggressive with tool results, drop in decay order
(oldest first, tool results before text), record the conclusion somewhere
durable before dropping the evidence, and `Search`/`Expand` before
re-fetching. It is a system-prompt addition, not a behaviour change — the
middleware and tools are untouched.

## Drop modes

- **Text** → `[dropped §N§]` placeholder.
- **Tool results, recent with small arguments** → skeleton: the call is
  kept, the result is stubbed.
- **Tool results, old, oversized, or arc drops** → removed entirely
  (an emptied `ToolResultMessage` is removed too).
- The newest `protected_messages` messages (and `protected_tokens` when
  set) are never dropped, nor is assistant text beside signed replay
  blocks. Drop modes are decided once, persisted, and replayed
  byte-identically.

Markers are stripped from resolved responses and from streamed
`TextDelta`/`ReasoningDelta` events before they reach the user.

## Scope

Tags are keyed by a scope resolved per step:

1. `participant:{agent}:{type}:{key}` when the agent has a participant
   (`forUser`/`forParticipant`) — stable from the first turn, so drops
   survive across prompts.
2. `conversation:{agent}:{id}` when only a conversation ID is known
   (`continue($id)` without a participant).
3. The per-run `invocationId` otherwise.

Tag identity is content-addressed (unique on scope, ordinal, part, and
content fingerprint), so rewritten history gets a fresh tag instead of
colliding.

## Configuration

```php
return [
    'tags_table' => 'better_context_tags',
    'pending_table' => 'better_context_pending_ops',

    'protected_messages' => 6,
    'protected_tokens' => null,          // cap the protected tail by estimated tokens

    'skeleton_window' => 20,             // tool calls older than this drop fully
    'skeleton_max_input_bytes' => 1024,  // arguments larger than this drop fully
];
```

## Known limits

- Scope is participant-level, not per-conversation: two conversations
  for the same participant share a scope. Tags are fingerprint-
  distinguished, so nothing collides, but dropping identical content
  at the same ordinal in one conversation drops it in the other. Use
  `continue($id)` without a participant for per-conversation isolation.
