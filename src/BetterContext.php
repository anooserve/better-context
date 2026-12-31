<?php

namespace Anooserve\BetterContext;

use Anooserve\BetterContext\Middleware\TagAndDrop;
use Anooserve\BetterContext\Tools\Expand;
use Anooserve\BetterContext\Tools\Reduce;
use Anooserve\BetterContext\Tools\Search;
use Anooserve\BetterContext\Tools\Status;
use Laravel\Ai\Contracts\HasMiddleware;
use Laravel\Ai\Contracts\HasTools;

/**
 * Drop this trait into an agent to enable better-context:
 *
 *   class SupportAgent implements Agent, HasMiddleware, HasTools {
 *       use Promptable, BetterContext;
 *   }
 *
 * The trait registers the tagging/dropping middleware and the
 * Reduce, Expand, Search and Status tools. Merge
 * `Instructions::text()` into the agent's instructions() so it manages
 * its context proactively (see README, "Context management").
 */
trait BetterContext
{
    public function middleware(): array
    {
        return [TagAndDrop::class];
    }

    public function tools(): iterable
    {
        // Container-resolved: tools need the Store/Scope bindings, and the
        // AI SDK passes instances through without re-resolving.
        return [app(Reduce::class), app(Expand::class), app(Search::class), app(Status::class)];
    }
}
