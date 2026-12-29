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

## Known limits

- Scope is per-run (`invocationId`); tools only get a per-call UUID, so
  the scoped binding is the bridge. Conversation-level scope is future work.
- Streaming `TextDelta` events are not marker-stripped (only resolved
  `StepResponse::$text`).
- Hermes ctx-reduce plugin: separate repo `~/code/hermes-ctx-reduce`,
  v1.0.0 committed `2d91d92`, live on default profile. Not this package.
