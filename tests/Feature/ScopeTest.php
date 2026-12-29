<?php

use Anooserve\BetterContext\Middleware\TagAndDrop;
use Anooserve\BetterContext\Scope;
use Anooserve\BetterContext\ScopeResolver;
use Anooserve\BetterContext\Tools\Reduce;
use Illuminate\Support\Facades\DB;
use Laravel\Ai\Concerns\RemembersConversations;
use Laravel\Ai\Contracts\Agent;
use Laravel\Ai\Contracts\RemembersConversations as RemembersConversationsContract;
use Laravel\Ai\Gateway\TextGenerationOptions;
use Laravel\Ai\Gateway\StepResponse;
use Laravel\Ai\Messages\AssistantMessage;
use Laravel\Ai\Messages\UserMessage;
use Laravel\Ai\PendingStep;
use Laravel\Ai\Responses\Data\FinishReason;
use Laravel\Ai\Responses\Data\Meta;
use Laravel\Ai\Responses\Data\TextUsage;
use Laravel\Ai\Tools\Request;

class BcParticipant
{
    public function __construct(public int $id) {}
}

class BcScopeAgent implements Agent, RemembersConversationsContract
{
    use \Laravel\Ai\Promptable, RemembersConversations;

    public function instructions(): string
    {
        return 'Be helpful.';
    }
}

function bcScopeStep(array $messages, ?BcScopeAgent $agent, string $invocationId): PendingStep
{
    return new PendingStep(
        number: 0, isFinalStep: true, provider: 'openai', model: 'test-model',
        instructions: 'Be helpful.', messages: $messages, tools: [], schema: null,
        options: $agent ? new TextGenerationOptions(agent: $agent) : null,
        invocationId: $invocationId,
    );
}

function bcScopeRun(array $messages, ?BcScopeAgent $agent, string $invocationId): array
{
    $captured = null;
    app(TagAndDrop::class)->handle(bcScopeStep($messages, $agent, $invocationId), function ($step) use (&$captured) {
        $captured = $step->messages;

        return new \Laravel\Ai\Gateway\StepResult(new StepResponse(
            text: 'ok', toolCalls: [], finishReason: FinishReason::Stop,
            usage: new TextUsage, meta: new Meta('openai', 'test-model'),
        ));
    });

    return $captured;
}

it('resolves participant scope, stable across turns and agent instances', function () {
    $agent = (new BcScopeAgent)->forParticipant(new BcParticipant(42));
    $step = bcScopeStep([], $agent, 'inv-turn-1');

    expect((new ScopeResolver)->resolve($step))
        ->toBe('participant:'.BcScopeAgent::class.':'.BcParticipant::class.':42');

    $otherInstance = (new BcScopeAgent)->forParticipant(new BcParticipant(42));
    expect((new ScopeResolver)->resolve(bcScopeStep([], $otherInstance, 'inv-turn-2')))
        ->toBe('participant:'.BcScopeAgent::class.':'.BcParticipant::class.':42');

    // Participant beats a conversation ID set after a completed turn
    // (RememberConversation re-attaches the participant via continue(..., as:)).
    $agent->continue('conv-99', as: new BcParticipant(42));
    expect((new ScopeResolver)->resolve(bcScopeStep([], $agent, 'inv-turn-3')))
        ->toStartWith('participant:');
});

it('resolves conversation scope when there is no participant, else invocation id', function () {
    $agent = (new BcScopeAgent)->continue('conv-99');
    expect((new ScopeResolver)->resolve(bcScopeStep([], $agent, 'inv-a')))
        ->toBe('conversation:'.BcScopeAgent::class.':conv-99');

    expect((new ScopeResolver)->resolve(bcScopeStep([], null, 'inv-b')))->toBe('inv-b');
});

it('applies a drop queued in turn 1 during turn 2 under the same participant', function () {
    config(['better-context.protected_messages' => 1]);

    $turn1 = [new UserMessage('first prompt'), new AssistantMessage('first answer')];
    bcScopeRun($turn1, (new BcScopeAgent)->forParticipant(new BcParticipant(42)), 'inv-turn-1');

    expect(DB::table('better_context_tags')->pluck('scope')->unique()->all())
        ->toBe(['participant:'.BcScopeAgent::class.':'.BcParticipant::class.':42']);

    app(Scope::class)->set('participant:'.BcScopeAgent::class.':'.BcParticipant::class.':42');
    expect(json_decode(app(Reduce::class)->handle(new Request(['drop' => '1'])), true)['queued'])->toBe([1]);

    $turn2 = [...$turn1, new UserMessage('second prompt')];
    $captured = bcScopeRun($turn2, (new BcScopeAgent)->forParticipant(new BcParticipant(42)), 'inv-turn-2');

    expect($captured[0]->content)->toBe('[dropped §1§]')
        ->and($captured[1]->content)->toBe('§2§ first answer')
        // Turn 1 tags were reused, not duplicated, under the participant scope.
        ->and(DB::table('better_context_tags')->count())->toBe(3);
});

it('gives rewritten history at the same ordinal a fresh tag instead of colliding', function () {
    bcScopeRun([new UserMessage('version one')], null, 'inv-same');
    bcScopeRun([new UserMessage('version two')], null, 'inv-same');

    $rows = DB::table('better_context_tags')->orderBy('id')->get();
    expect($rows)->toHaveCount(2)
        ->and($rows[0]->original)->toBe('version one')
        ->and($rows[1]->original)->toBe('version two')
        ->and((int) $rows[0]->id)->not->toBe((int) $rows[1]->id);
});
