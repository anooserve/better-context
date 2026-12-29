<?php

namespace Anooserve\BetterContext\Middleware;

use Anooserve\BetterContext\ApplyDrops;
use Anooserve\BetterContext\Scope;
use Anooserve\BetterContext\ScopeResolver;
use Anooserve\BetterContext\Store;
use Anooserve\BetterContext\Tagger;
use Closure;
use Laravel\Ai\PendingStep;

/**
 * Tag the step copy, apply pending drops, then strip any echoed markers
 * from the response. Stored history is never touched: withMessages()
 * only replaces what this step sends.
 */
class TagAndDrop
{
    public function __construct(
        protected Store $store,
        protected Scope $scope,
    ) {}

    public function handle(PendingStep $step, Closure $next): mixed
    {
        $scope = (new ScopeResolver)->resolve($step);
        $this->scope->set($scope);

        $tagged = (new Tagger($this->store))->tag($step->messages, $scope);
        $prepared = (new ApplyDrops(
            $this->store,
            protectedMessages: (int) config('better-context.protected_messages', 6),
            protectedTokens: config('better-context.protected_tokens'),
            skeletonWindow: (int) config('better-context.skeleton_window', 20),
            skeletonMaxInputBytes: (int) config('better-context.skeleton_max_input_bytes', 1024),
        ))->apply($tagged, $scope);

        $result = $next($step->withMessages($prepared));

        $result->then(function ($response) {
            $response->text = Tagger::stripAllMarkers($response->text);
        });

        return $result;
    }
}
