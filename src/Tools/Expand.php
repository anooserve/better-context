<?php

namespace Anooserve\BetterContext\Tools;

use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Ai\Tools\Request;

class Expand extends BaseTool
{
    public function description(): string
    {
        return 'Recover the original content of a tagged or dropped item by tag number.';
    }

    public function handle(Request $request): string
    {
        $tag = filter_var($request['tag'] ?? null, FILTER_VALIDATE_INT);
        if ($tag === false) {
            return $this->json(['error' => 'tag must be an integer']);
        }

        $row = $this->store->getTagById($this->scope(), $tag);
        if ($row === null) {
            return $this->json(['error' => "Unknown tag §{$tag}§"]);
        }

        return $this->json([
            'tag' => $tag,
            'kind' => $row->kind,
            'status' => $row->status,
            'drop_mode' => $row->drop_mode,
            'content' => $row->original,
        ]);
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'tag' => $schema->integer()->description('Tag number N from §N§.')->required(),
        ];
    }
}
