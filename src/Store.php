<?php

namespace Anooserve\BetterContext;

use Illuminate\Support\Facades\DB;

/**
 * Tag storage. Identity is (scope, ordinal, part) guarded by a content
 * fingerprint: rewritten history at the same ordinal gets a fresh tag.
 */
class Store
{
    public function __construct(
        protected string $tagsTable = 'better_context_tags',
        protected string $pendingTable = 'better_context_pending_ops',
    ) {}

    public function findTag(string $scope, int $ordinal, string $part): ?object
    {
        return DB::table($this->tagsTable)
            ->where('scope', $scope)
            ->where('ordinal', $ordinal)
            ->where('part', $part)
            ->first();
    }

    public function insertTag(string $scope, int $ordinal, string $part, string $kind, string $fingerprint, string $original): int
    {
        $id = DB::table($this->tagsTable)->insertGetId([
            'scope' => $scope,
            'ordinal' => $ordinal,
            'part' => $part,
            'kind' => $kind,
            'fingerprint' => $fingerprint,
            'original' => $original,
            'status' => 'active',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return (int) $id;
    }

    public static function fingerprint(string $content): string
    {
        return substr(hash('sha256', $content), 0, 16);
    }
}
