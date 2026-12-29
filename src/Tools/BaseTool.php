<?php

namespace Anooserve\BetterContext\Tools;

use Anooserve\BetterContext\Scope;
use Anooserve\BetterContext\Store;
use Laravel\Ai\Contracts\Tool;
use Laravel\Ai\Tools\Request;

abstract class BaseTool implements Tool
{
    public function __construct(
        protected Store $store,
        protected Scope $scope,
    ) {}

    protected function scope(): string
    {
        return $this->scope->current ?? 'default';
    }

    /** @return array<string, mixed> */
    protected function json(array $payload): string
    {
        return json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }
}
