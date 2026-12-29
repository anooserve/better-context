<?php

namespace Anooserve\BetterContext;

use Illuminate\Support\ServiceProvider;

class BetterContextServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__.'/../config/better-context.php', 'better-context');

        // Scoped: one Scope per request lifecycle, shared by the
        // middleware (which sets it) and the Reduce/Expand/Search/Status tools (which read it).
        $this->app->scoped(Scope::class, fn () => new Scope);

        $this->app->bind(Store::class, function () {
            return new Store(
                config('better-context.tags_table', 'better_context_tags'),
                config('better-context.pending_table', 'better_context_pending_ops'),
            );
        });
    }

    public function boot(): void
    {
        $this->loadMigrationsFrom(__DIR__.'/../database/migrations');

        $this->publishes([
            __DIR__.'/../config/better-context.php' => config_path('better-context.php'),
        ], 'better-context-config');
    }
}
