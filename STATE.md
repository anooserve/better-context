# better-context state

Package: `anooserve/better-context` (PHP, Laravel AI SDK 1.x middleware).
Repo: `~/code/better-context`. Tests run in Docker (`better-context-php`
image, PHP 8.4-cli + composer + zip/pdo_sqlite) — this host has no PHP.

## Done

- Spike committed `b769a18`: `TagAndDrop` middleware tags user/assistant
  text on the `withMessages()` step copy only, persists originals,
  idempotent by fingerprint; `then()` strips echoed `§N§` markers.
  `BetterContext` trait registers the middleware. 3/3 Pest tests.
- v0.1: `Scope` (scoped container binding, set by middleware before
  `$next()`), `Store` (queue, force-full, arcs, search), `Tagger` tags
  `ToolResultMessage` entries via the string form of `ToolResult::text()`,
  `ApplyDrops` (protection: last 6 messages / protected_tokens; drop
  modes placeholder / skeleton_real / full; arc force-full; reasoning
  veto on non-empty `replayBlocks`, applied globally), four tools in
  `src/Tools/` (`Reduce`, `Expand`, `Search`, `Status`, container-
  resolved from the trait), config for `protected_tokens`,
  `skeleton_window`, `skeleton_max_input_bytes`. 11/11 Pest tests.
- Conversation-level scope: `ScopeResolver` reads the agent from
  `PendingStep::$options` — `participant:{agent}:{type}:{key}` when a
  participant is set (stable from turn 1; conversation IDs are only
  set after a turn completes), else `conversation:{agent}:{id}`, else
  `invocationId`. Tag identity is content-addressed: unique key
  includes `fingerprint`, so rewritten history gets a fresh tag.
  15/15 Pest tests.
- Integration test (`tests/Integration/`, skipped unless
  `DESKTOP_LLM_URL`/`DESKTOP_LLM_KEY` are set) runs real two-turn
  conversations against the desktop OpenAI-compatible server
  (`openai-compatible` driver). Caught and fixed: the conversation
  store rebuilds user turns as generic `Message` instances, which
  `Tagger`/`ApplyDrops` now tag by role. 18/18 tests pass.
- Streaming: `MarkerStripper` strips `§N§` from `TextDelta` and
  `ReasoningDelta` events as they flow, holding back markers split
  across deltas. Coverage added for `protected_tokens`, skeleton
  window age expiry, skeleton byte cap, and re-drop idempotence.
  23/23 tests pass.
- Released as `v0.1.0` (local tag; no git remote configured yet).
  README added; a live streaming integration test verifies no
  `§` markers leak in `TextDelta` events against the desktop server.
  24/24 tests pass.

## Known limits

- Scope is participant-level, not per-conversation: two conversations
  for the same participant share a scope. Tags are fingerprint-
  distinguished, so no collisions, but dropping identical content at
  the same ordinal in one conversation drops it in the other. Use
  `continue($id)` without a participant for per-conversation isolation.
- Hermes better-context plugin: separate repo `~/code/better-context-hermes`,
  v1.1.0 (renamed from ctx-reduce), installed on default profile,
  pending a gateway restart to activate.
