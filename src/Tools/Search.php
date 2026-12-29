<?php

namespace Anooserve\BetterContext\Tools;

use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Ai\Tools\Request;

class Search extends BaseTool
{
    public function description(): string
    {
        return 'Search this conversation\'s tagged history (including dropped items) by substring. Returns snippets only; use Expand for the full text.';
    }

    public function handle(Request $request): string
    {
        $query = (string) ($request['query'] ?? '');
        $limit = filter_var($request['limit'] ?? 10, FILTER_VALIDATE_INT) ?: 10;

        return $this->json([
            'query' => $query,
            'results' => $this->store->search($this->scope(), $query, $limit),
        ]);
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'query' => $schema->string()->description('Substring to find (case-insensitive).')->required(),
            'limit' => $schema->integer()->description('Max results (default 10, max 25).'),
        ];
    }
}
