<?php

namespace Anooserve\BetterContext\Middleware;

use Anooserve\BetterContext\ApplyDrops;
use Anooserve\BetterContext\MarkerStripper;
use Anooserve\BetterContext\Scope;
use Anooserve\BetterContext\ScopeResolver;
use Anooserve\BetterContext\Store;
use Anooserve\BetterContext\Tagger;
use Closure;
use Laravel\Ai\Gateway\StepResult;
use Laravel\Ai\PendingStep;
use Laravel\Ai\Streaming\Events\ReasoningDelta;
use Laravel\Ai\Streaming\Events\TextDelta;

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

        return $result->streamed() ? $this->stripStream($result) : $result;
    }

    /**
     * Wrap a streamed step so TextDelta/ReasoningDelta deltas are
     * marker-stripped as they flow, holding back incomplete markers
     * that split across deltas.
     */
    protected function stripStream(StepResult $result): StepResult
    {
        $text = new MarkerStripper;
        $reasoning = new MarkerStripper;

        $stream = (function () use ($result, $text, $reasoning) {
            foreach ($result as $event) {
                if ($event instanceof TextDelta) {
                    $stripped = $text->push($event->delta);
                    if ($stripped !== '') {
                        yield new TextDelta($event->id, $event->messageId, $stripped, $event->timestamp);
                    }
                } elseif ($event instanceof ReasoningDelta) {
                    $stripped = $reasoning->push($event->delta);
                    if ($stripped !== '') {
                        yield new ReasoningDelta($event->id, $event->reasoningId, $stripped, $event->timestamp, $event->summary);
                    }
                } else {
                    yield $event;
                }
            }

            if (($tail = $text->flush()) !== '') {
                yield new TextDelta('', '', $tail, 0);
            }
            if (($tail = $reasoning->flush()) !== '') {
                yield new ReasoningDelta('', '', $tail, 0);
            }

            return $result->response();
        })();

        return new StepResult($stream, $result->step, $result->context, $result->startedAt);
    }
}
