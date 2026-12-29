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

    public function findTag(string $scope, int $ordinal, string $part, ?string $fingerprint = null): ?object
    {
        return DB::table($this->tagsTable)
            ->where('scope', $scope)
            ->where('ordinal', $ordinal)
            ->where('part', $part)
            ->when($fingerprint !== null, fn ($q) => $q->where('fingerprint', $fingerprint))
            ->first();
    }

    public function getTagById(string $scope, int $id): ?object
    {
        return DB::table($this->tagsTable)
            ->where('scope', $scope)
            ->where('id', $id)
            ->first();
    }

    public function insertTag(
        string $scope, int $ordinal, string $part, string $kind, string $fingerprint, string $original,
        ?string $toolCallId = null, ?int $arcOrdinal = null,
    ): int {
        return (int) DB::table($this->tagsTable)->insertGetId([
            'scope' => $scope,
            'ordinal' => $ordinal,
            'part' => $part,
            'kind' => $kind,
            'fingerprint' => $fingerprint,
            'original' => $original,
            'status' => 'active',
            'tool_call_id' => $toolCallId,
            'arc_ordinal' => $arcOrdinal,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    public function setTagArc(string $scope, int $id, ?string $toolCallId, ?int $arcOrdinal): void
    {
        $update = ['updated_at' => now()];

        if ($toolCallId !== null) {
            $update['tool_call_id'] = DB::raw('COALESCE(tool_call_id, '.DB::connection()->getPdo()->quote($toolCallId).')');
        }

        if ($arcOrdinal !== null) {
            $update['arc_ordinal'] = DB::raw('COALESCE(arc_ordinal, '.$arcOrdinal.')');
        }

        DB::table($this->tagsTable)
            ->where('scope', $scope)
            ->where('id', $id)
            ->update($update);
    }

    public function setTagDropped(string $scope, int $id, string $mode): void
    {
        DB::table($this->tagsTable)
            ->where('scope', $scope)
            ->where('id', $id)
            ->update(['status' => 'dropped', 'drop_mode' => $mode, 'updated_at' => now()]);
    }

    public function queueDrop(string $scope, int $tagId, bool $forceFull = false): void
    {
        DB::table($this->pendingTable)->insertOrIgnore([
            'scope' => $scope,
            'tag_id' => $tagId,
            'operation' => 'drop',
            'force_full' => $forceFull,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    /** @return int[] */
    public function pendingDrops(string $scope): array
    {
        return DB::table($this->pendingTable)
            ->where('scope', $scope)
            ->orderBy('id')
            ->pluck('tag_id')
            ->map(fn ($id) => (int) $id)
            ->all();
    }

    /** @return int[] */
    public function pendingForceFull(string $scope): array
    {
        return DB::table($this->pendingTable)
            ->where('scope', $scope)
            ->where('force_full', true)
            ->pluck('tag_id')
            ->map(fn ($id) => (int) $id)
            ->all();
    }

    public function removePendingOp(string $scope, int $tagId): void
    {
        DB::table($this->pendingTable)
            ->where('scope', $scope)
            ->where('tag_id', $tagId)
            ->delete();
    }

    /**
     * Tool-result tag ids in the arc containing the seed tag. The seed may
     * be a tool tag (its arc_ordinal) or the issuing assistant message's
     * text tag (its ordinal is the arc head). Null when unknown or no arc.
     *
     * @return int[]|null
     */
    public function arcToolTagNumbers(string $scope, int $seedId): ?array
    {
        $seed = $this->getTagById($scope, $seedId);

        if ($seed === null) {
            return null;
        }

        if ($seed->kind === 'tool') {
            if ($seed->arc_ordinal === null) {
                return null;
            }

            $arc = (int) $seed->arc_ordinal;
        } elseif ($seed->kind === 'assistant') {
            $arc = (int) $seed->ordinal;
        } else {
            return [];
        }

        return DB::table($this->tagsTable)
            ->where('scope', $scope)
            ->where('kind', 'tool')
            ->where('arc_ordinal', $arc)
            ->orderBy('id')
            ->pluck('id')
            ->map(fn ($id) => (int) $id)
            ->all();
    }

    /** @return array<int, array{tag: int, kind: string, status: string, drop_mode: ?string, snippet: string}> */
    public function search(string $scope, string $query, int $limit = 10): array
    {
        $query = trim($query);

        if ($query === '') {
            return [];
        }

        $escaped = str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $query);

        $rows = DB::table($this->tagsTable)
            ->where('scope', $scope)
            ->whereRaw("original LIKE ? ESCAPE '\\'", ["%{$escaped}%"])
            ->orderBy('id')
            ->limit(max(1, min($limit, 25)))
            ->get();

        return $rows->map(function (object $row) use ($query) {
            $text = (string) $row->original;
            $idx = stripos($text, $query);
            $start = max(0, $idx - 60);
            $end = min(strlen($text), $idx + strlen($query) + 60);
            $snippet = ($start ? '…' : '').str_replace("\n", ' ', substr($text, $start, $end - $start)).($end < strlen($text) ? '…' : '');

            return [
                'tag' => (int) $row->id,
                'kind' => $row->kind,
                'status' => $row->status,
                'drop_mode' => $row->drop_mode,
                'snippet' => $snippet,
            ];
        })->all();
    }

    public static function fingerprint(string $content): string
    {
        return substr(hash('sha256', $content), 0, 16);
    }
}
