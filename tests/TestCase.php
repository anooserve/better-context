<?php

namespace Anooserve\BetterContext\Tests;

// Pest includes tests/*.php directly and also autoloads this class via
// uses(), so guard against a double declaration.
if (! class_exists(__NAMESPACE__.'\\TestCase', false)) {
    abstract class TestCase extends \Orchestra\Testbench\TestCase
    {
        use \Illuminate\Foundation\Testing\RefreshDatabase;

        protected function getPackageProviders($app): array
        {
            return [\Anooserve\BetterContext\BetterContextServiceProvider::class, \Laravel\Ai\AiServiceProvider::class];
        }

        protected function getEnvironmentSetUp($app): void
        {
            $app['config']->set('database.default', 'testing');
            $app['config']->set('database.connections.testing', [
                'driver' => 'sqlite',
                'database' => ':memory:',
                'prefix' => '',
            ]);
        }
    }
}
