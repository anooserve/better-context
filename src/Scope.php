<?php

namespace Anooserve\BetterContext;

/**
 * Current run scope, set by the middleware before $next() and read by
 * the Reduce/Expand/Search/Status tools. Scoped container binding: reset per request lifecycle.
 * (PendingStep carries invocationId but tools only get a per-call UUID,
 * so the binding is the only reliable bridge.)
 */
class Scope
{
    public ?string $current = null;

    public function set(string $scope): void
    {
        $this->current = $scope;
    }
}
