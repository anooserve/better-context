<?php

namespace Anooserve\BetterContext\Middleware;

use Anooserve\BetterContext\Store;
use Anooserve\BetterContext\Tagger;
use Closure;
use Laravel\Ai\PendingStep;

/**
 * Spike: tag user/assistant text on the step copy only, then strip any
 * echoed markers from the response. Drops, tool results, and arcs land
 * in later phases.
 */
class TagAndDrop
{
    public function __construct(protected Store $store) {}

    public function handle(PendingStep $step, Closure $next): mixed
    {
        $scope = $step->invocationId ?? 'default';
        $tagged = (new Tagger($this->store))->tag($step->messages, $scope);

        $result = $next($step->withMessages($tagged));

        $result->then(function ($response) {
            $response->text = Tagger::stripAllMarkers($response->text);
        });

        return $result;
    }
}
