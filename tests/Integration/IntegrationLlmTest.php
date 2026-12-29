<?php

use Anooserve\BetterContext\BetterContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Laravel\Ai\Concerns\RemembersConversations;
use Laravel\Ai\Contracts\Agent;
use Laravel\Ai\Contracts\HasMiddleware;
use Laravel\Ai\Contracts\HasTools;
use Laravel\Ai\Contracts\RemembersConversations as RemembersConversationsContract;

class IntegrationParticipant
{
    public function __construct(public int $id) {}
}

class IntegrationTestAgent implements Agent, HasMiddleware, HasTools, RemembersConversationsContract
{
    use \Laravel\Ai\Promptable, RemembersConversations, BetterContext;

    public function instructions(): string
    {
        return 'You are a concise test assistant. Answer briefly.';
    }
}

beforeEach(function () {
    if (env('LLM_URL') === null || env('LLM_KEY') === null || env('LLM_MODEL') === null) {
        $this->markTestSkipped('Set LLM_URL, LLM_KEY and LLM_MODEL to run against an OpenAI-compatible LLM server.');
    }

    // AiServiceProvider does not load its migrations; the conversation
    // store needs these tables for RemembersConversations agents.
    if (! Schema::hasTable('agent_conversations')) {
        $migration = require __DIR__.'/../../vendor/laravel/ai/database/migrations/2026_01_11_000001_create_agent_conversations_table.php';
        $migration->up();
    }

    config([
        'ai.providers.llm' => [
            'driver' => 'openai-compatible',
            'url' => env('LLM_URL'),
            'key' => env('LLM_KEY'),
        ],
        'ai.default' => 'llm',
    ]);
});

function integrationPrompt(IntegrationTestAgent $agent, string $text): \Laravel\Ai\Responses\AgentResponse
{
    return $agent->prompt($text, provider: "llm", model: env("LLM_MODEL"));
}

it('tags two real turns under one participant scope', function () {
    $participant = new IntegrationParticipant(7);

    $first = integrationPrompt((new IntegrationTestAgent)->forParticipant($participant), 'What is 2 + 2? Reply with just the number.');

    expect($first->text)->not->toBe('')
        ->and($first->text)->not->toContain('§');

    $tagsAfterFirst = DB::table('better_context_tags')->orderBy('id')->get();
    $scope = $tagsAfterFirst->first()->scope;
    expect($scope)->toStartWith('participant:IntegrationTestAgent:')
        ->and($tagsAfterFirst->pluck('scope')->unique())->toHaveCount(1);

    $firstIds = $tagsAfterFirst->pluck('id')->all();

    $second = integrationPrompt((new IntegrationTestAgent)->continueLastConversation($participant), 'And what is that number times 3? Reply with just the number.');

    expect($second->text)->not->toBe('')
        ->and($second->text)->not->toContain('§');

    $tagsAfterSecond = DB::table('better_context_tags')->orderBy('id')->get();
    expect($tagsAfterSecond->pluck('scope')->unique()->all())->toBe([$scope])
        // Turn 1 tags reused, not duplicated, under the same scope.
        ->and($tagsAfterSecond->pluck('id')->take(count($firstIds))->all())->toBe($firstIds)
        ->and($tagsAfterSecond->count())->toBeGreaterThan(count($firstIds));
});

it('strips markers from a live streamed response', function () {
    $participant = new IntegrationParticipant(9);

    $text = '';
    foreach ((new IntegrationTestAgent)->forParticipant($participant)->stream(
        'Repeat this exactly: §7§ hello streaming',
        provider: "llm", model: env("LLM_MODEL"),
    ) as $event) {
        if ($event instanceof \Laravel\Ai\Streaming\Events\TextDelta) {
            $text .= $event->delta;
        }
    }

    expect($text)->not->toBe('')
        ->and($text)->not->toContain('§')
        ->and(DB::table('better_context_tags')->count())->toBeGreaterThan(0);
});

it('lets the model drop a tag with the Reduce tool, applied on the next turn', function () {
    config(['better-context.protected_messages' => 0]);
    $participant = new IntegrationParticipant(8);

    $first = integrationPrompt((new IntegrationTestAgent)->forParticipant($participant), 'Remember this unique word: ZORPQUUX. Reply with just ZORPQUUX.');

    expect($first->text)->toContain('ZORPQUUX');

    $response = integrationPrompt(
        (new IntegrationTestAgent)->continueLastConversation($participant),
        'Use the Reduce tool with drop set to "1", then reply with just DONE.',
    );

    $calledReduce = $response->toolCalls->contains(fn ($call) => $call->name === 'Reduce');
    expect($calledReduce, 'Model did not call the Reduce tool: '.$response->text)->toBeTrue();

    $tag = DB::table('better_context_tags')->where('id', 1)->first();
    expect($tag->status)->toBe('dropped');

    $next = integrationPrompt((new IntegrationTestAgent)->continueLastConversation($participant), 'What unique word did I ask you to remember?');
    expect($next->text)->not->toBe('');
});
