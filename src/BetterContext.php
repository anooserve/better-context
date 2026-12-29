<?php

namespace Anooserve\BetterContext;

use Anooserve\BetterContext\Middleware\TagAndDrop;
use Laravel\Ai\Contracts\HasMiddleware;

/**
 * Drop this trait into an agent to enable better-context:
 *
 *   class SupportAgent implements Agent, HasMiddleware {
 *       use Promptable, BetterContext;
 *   }
 */
trait BetterContext
{
    public function middleware(): array
    {
        return [TagAndDrop::class];
    }
}
