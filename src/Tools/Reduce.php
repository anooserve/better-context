<?php

namespace Anooserve\BetterContext\Tools;

use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Ai\Tools\Request;

class Reduce extends BaseTool
{
    public function description(): string
    {
        return 'Stamp tagged items (§N§) as no longer needed. Queue-only: items stay readable until the next request rebuild, then become placeholders or are removed. Use arc:N to drop every tool result issued by the arc containing tag N.';
    }

    public function handle(Request $request): string
    {
        $scope = $this->scope();
        $drop = (string) ($request['drop'] ?? '');

        $arcSeeds = [];
        $plain = [];
        foreach (explode(',', $drop) as $token) {
            $token = trim($token);
            if ($token === '') {
                continue;
            }
            if (str_starts_with(strtolower($token), 'arc:')) {
                if (! ctype_digit(trim(substr($token, 4)))) {
                    return $this->json(['error' => "Invalid arc syntax: {$token}"]);
                }
                $arcSeeds[] = (int) trim(substr($token, 4));
            } else {
                $plain[] = $token;
            }
        }

        try {
            $ids = $plain === [] ? [] : $this->parseRanges(implode(',', $plain));
        } catch (\InvalidArgumentException $e) {
            return $this->json(['error' => 'Invalid range syntax: '.$e->getMessage()]);
        }

        $expanded = [];
        foreach ($arcSeeds as $seed) {
            $members = $this->store->arcToolTagNumbers($scope, $seed);
            if ($members === null) {
                return $this->json(['error' => "Unknown arc seed tag §{$seed}§"]);
            }
            if ($members === []) {
                return $this->json(['error' => "Tag §{$seed}§ belongs to no tool arc"]);
            }
            $expanded = [...$expanded, ...$members];
        }

        $unique = array_values(array_unique([...$ids, ...$expanded]));
        $unknown = [];
        $rows = [];
        foreach ($unique as $id) {
            $row = $this->store->getTagById($scope, $id);
            if ($row === null) {
                $unknown[] = $id;
            } else {
                $rows[$id] = $row;
            }
        }
        if ($unknown !== []) {
            return $this->json(['error' => 'Unknown tag(s): '.implode(', ', array_map(fn ($n) => "§{$n}§", $unknown))]);
        }

        $pending = array_flip($this->store->pendingDrops($scope));
        $arcSet = array_flip($expanded);
        $queued = [];
        foreach ($unique as $id) {
            if ($rows[$id]->status === 'active' && ! isset($pending[$id])) {
                $queued[] = $id;
            }
        }
        foreach ($queued as $id) {
            $this->store->queueDrop($scope, $id, isset($arcSet[$id]));
        }

        return $this->json([
            'queued' => $queued,
            'arcs_expanded' => array_combine(
                array_map(fn ($seed) => (string) $seed, $arcSeeds),
                array_map(fn ($seed) => $this->store->arcToolTagNumbers($scope, $seed) ?? [], $arcSeeds),
            ),
            'already_dropped_or_queued' => array_values(array_diff($unique, $queued)),
        ]);
    }

    /** @return int[] */
    protected function parseRanges(string $input): array
    {
        $ids = [];
        foreach (explode(',', $input) as $token) {
            $token = trim($token);
            if ($token === '' || ! preg_match('/^(\d+)(?:-(\d+))?$/', $token, $m)) {
                throw new \InvalidArgumentException($token);
            }
            $start = (int) $m[1];
            $end = isset($m[2]) ? (int) $m[2] : $start;
            if ($start < 1 || $end < $start) {
                throw new \InvalidArgumentException($token);
            }
            $ids = [...$ids, ...range($start, $end)];
        }

        return $ids;
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'drop' => $schema->string()
                ->description('Tag IDs: "3-5", "1,2,9", "1-5,8,12-15". Or "arc:N" to drop every tool result issued by the arc containing tag N.')
                ->required(),
        ];
    }
}
