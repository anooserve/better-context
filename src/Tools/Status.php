<?php

namespace Anooserve\BetterContext\Tools;

use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Ai\Tools\Request;

class Status extends BaseTool
{
    public function description(): string
    {
        return 'Report better-context state: pending drops and tag counts for this conversation.';
    }

    public function handle(Request $request): string
    {
        $scope = $this->scope();

        return $this->json([
            'pending_drops' => $this->store->pendingDrops($scope),
            'active_tags' => \Illuminate\Support\Facades\DB::table($this->tagsTable())
                ->where('scope', $scope)->where('status', 'active')->count(),
            'dropped_tags' => \Illuminate\Support\Facades\DB::table($this->tagsTable())
                ->where('scope', $scope)->where('status', 'dropped')->count(),
        ]);
    }

    protected function tagsTable(): string
    {
        return config('better-context.tags_table', 'better_context_tags');
    }

    public function schema(JsonSchema $schema): array
    {
        return [];
    }
}
