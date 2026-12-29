<?php

use Anooserve\BetterContext\Middleware\TagAndDrop;
use Anooserve\BetterContext\Scope;
use Anooserve\BetterContext\Store;
use Anooserve\BetterContext\Tools\Expand;
use Anooserve\BetterContext\Tools\Reduce;
use Anooserve\BetterContext\Tools\Search;
use Anooserve\BetterContext\Tools\Status;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Laravel\Ai\Gateway\StepResponse;
use Laravel\Ai\Messages\AssistantMessage;
use Laravel\Ai\Messages\ToolResultMessage;
use Laravel\Ai\Messages\UserMessage;
use Laravel\Ai\PendingStep;
use Laravel\Ai\Responses\Data\FinishReason;
use Laravel\Ai\Responses\Data\Meta;
use Laravel\Ai\Responses\Data\TextUsage;
use Laravel\Ai\Responses\Data\ToolCall;
use Laravel\Ai\Responses\Data\ToolResult;
use Laravel\Ai\Tools\Request;

function bcStep(array $messages): PendingStep
{
    return new PendingStep(
        number: 0, isFinalStep: true, provider: 'openai', model: 'test-model',
        instructions: 'Be helpful.', messages: $messages, tools: [], schema: null,
        options: null, invocationId: 'inv-1',
    );
}

function bcRun(array $messages): array
{
    $captured = null;
    app(TagAndDrop::class)->handle(bcStep($messages), function ($step) use (&$captured) {
        $captured = $step->messages;

        return new \Laravel\Ai\Gateway\StepResult(new StepResponse(
            text: 'ok', toolCalls: [], finishReason: FinishReason::Stop,
            usage: new TextUsage, meta: new Meta('openai', 'test-model'),
        ));
    });

    return $captured;
}

/** 8 messages: tags 1..8 in order. Ordinals 0-1 are outside the 6-message protected tail. */
function bcHistory(): array
{
    return [
        new UserMessage('hello there unique-alpha'),
        new AssistantMessage('calling tool one', new Collection([new ToolCall(id: 'c1', name: 'fetch', arguments: ['q' => 'alpha'])])),
        new ToolResultMessage(new Collection([new ToolResult(id: 'c1', name: 'fetch', arguments: ['q' => 'alpha'], result: 'result-alpha-body')])),
        new UserMessage('second user message'),
        new AssistantMessage('calling tool two', new Collection([new ToolCall(id: 'c2', name: 'fetch', arguments: ['q' => 'beta'])])),
        new ToolResultMessage(new Collection([new ToolResult(id: 'c2', name: 'fetch', arguments: ['q' => 'beta'], result: 'result-beta-body')])),
        new UserMessage('third user message'),
        new AssistantMessage('final answer'),
    ];
}

function bcTool(string $class, array $args): array
{
    app(Scope::class)->set('inv-1');

    return json_decode(app($class)->handle(new Request($args)), true, flags: JSON_THROW_ON_ERROR);
}

it('tags tool results and records arc linkage', function () {
    $captured = bcRun(bcHistory());

    expect($captured[2]->toolResults[0]->text())->toStartWith('§3§ result-alpha-body')
        ->and($captured[5]->toolResults[0]->text())->toStartWith('§6§ result-beta-body');

    $rows = DB::table('better_context_tags')->where('kind', 'tool')->orderBy('id')->get();
    expect($rows)->toHaveCount(2)
        ->and((int) $rows[0]->id)->toBe(3)
        ->and($rows[0]->arc_ordinal)->toBe(1)
        ->and($rows[1]->arc_ordinal)->toBe(4);
});

it('drops text to a placeholder and tool results to full via arc', function () {
    config(['better-context.protected_messages' => 2]); // only ordinals 6-7 protected
    bcRun(bcHistory());
    expect(bcTool(Reduce::class, ['drop' => 'arc:2'])['arcs_expanded'])->toBe(['2' => [3]]);

    $captured = bcRun(bcHistory());
    expect($captured)->toHaveCount(7) // ToolResultMessage for c1 removed entirely
        ->and($captured[0]->content)->toBe('§1§ hello there unique-alpha');
    expect(DB::table('better_context_tags')->where('id', 3)->first()->drop_mode)->toBe('full');
});

it('skeletons a recent small-argument tool drop, keeping the call', function () {
    config(['better-context.protected_messages' => 2]);
    bcRun(bcHistory());
    expect(bcTool(Reduce::class, ['drop' => '6'])['queued'])->toBe([6]);

    $captured = bcRun(bcHistory());
    $result = $captured[5]->toolResults[0];
    expect($result->id)->toBe('c2')
        ->and($result->arguments)->toBe(['q' => 'beta'])
        ->and($result->text())->toBe('[dropped §6§]')
        ->and(DB::table('better_context_tags')->where('id', 6)->first()->drop_mode)->toBe('skeleton_real');
});

it('drops unprotected text to a placeholder and keeps protected tags queued', function () {
    bcRun(bcHistory());
    bcTool(Reduce::class, ['drop' => '1,7']); // 7 is inside the last-6 protected tail

    $captured = bcRun(bcHistory());
    expect($captured[0]->content)->toBe('[dropped §1§]')
        ->and($captured[6]->content)->toBe('§7§ third user message');

    $store = app(Store::class);
    expect($store->pendingDrops('inv-1'))->toContain(7)
        ->and($store->pendingDrops('inv-1'))->not->toContain(1)
        ->and(DB::table('better_context_tags')->where('id', 1)->first()->drop_mode)->toBe('placeholder');
});

it('never drops assistant text beside replay blocks, even outside the protected tail', function () {
    $history = bcHistory();
    $history[1] = new AssistantMessage('thinking reply', new Collection([new ToolCall(id: 'c1', name: 'fetch', arguments: ['q' => 'alpha'])]), [['type' => 'thinking']]);

    bcRun($history);
    bcTool(Reduce::class, ['drop' => '2']);

    $captured = bcRun($history);
    expect($captured[1]->content)->toBe('§2§ thinking reply')
        ->and(DB::table('better_context_tags')->where('id', 2)->first()->status)->toBe('active');
});

it('Expand, Search and Status report from the same scope', function () {
    bcRun(bcHistory());
    bcTool(Reduce::class, ['drop' => '1']);

    expect(bcTool(Expand::class, ['tag' => 1])['content'])->toBe('hello there unique-alpha')
        ->and(bcTool(Expand::class, ['tag' => 999]))->toHaveKey('error');

    $search = bcTool(Search::class, ['query' => 'result-beta']);
    expect($search['results'])->toHaveCount(1)
        ->and($search['results'][0]['tag'])->toBe(6)
        ->and($search['results'][0]['snippet'])->toContain('result-beta-body');

    $status = bcTool(Status::class, []);
    expect($status['active_tags'])->toBe(8)
        ->and($status['dropped_tags'])->toBe(0)
        ->and($status['pending_drops'])->toBe([1]);

    expect(bcTool(Reduce::class, ['drop' => '999']))->toHaveKey('error')
        ->and(bcTool(Reduce::class, ['drop' => '5-2']))->toHaveKey('error');
});

it('trait registers container-resolved tools', function () {
    $agent = new class implements \Laravel\Ai\Contracts\Agent, \Laravel\Ai\Contracts\HasTools {
        use \Laravel\Ai\Promptable, \Anooserve\BetterContext\BetterContext;

        public function instructions(): string
        {
            return 'Be helpful.';
        }
    };

    $tools = $agent->tools();
    expect($tools)->toHaveCount(4)
        ->and($tools[0])->toBeInstanceOf(Reduce::class)
        ->and($tools[1])->toBeInstanceOf(Expand::class)
        ->and($tools[2])->toBeInstanceOf(Search::class)
        ->and($tools[3])->toBeInstanceOf(Status::class);
});

it('protected_tokens stops the protected tail before protected_messages does', function () {
    // Each history message is ~5 estimated tokens; a 6-token cap protects
    // only the newest message, so ordinal 5 is droppable despite the
    // default 6-message window.
    config(['better-context.protected_tokens' => 6]);
    bcRun(bcHistory());
    bcTool(Reduce::class, ['drop' => '6,8']);

    $captured = bcRun(bcHistory());
    expect(DB::table('better_context_tags')->where('id', 6)->first()->status)->toBe('dropped')
        ->and(app(Store::class)->pendingDrops('inv-1'))->toContain(8);
});

it('forces full for tool drops older than the skeleton window', function () {
    config(['better-context.protected_messages' => 0, 'better-context.skeleton_window' => 1]);
    bcRun(bcHistory());
    bcTool(Reduce::class, ['drop' => '3']); // c1 has one later tool call: age 1 >= window

    $captured = bcRun(bcHistory());
    expect(DB::table('better_context_tags')->where('id', 3)->first()->drop_mode)->toBe('full')
        ->and($captured)->toHaveCount(7);
});

it('forces full when tool arguments exceed the skeleton byte cap', function () {
    config(['better-context.protected_messages' => 0, 'better-context.skeleton_max_input_bytes' => 5]);
    bcRun(bcHistory());
    bcTool(Reduce::class, ['drop' => '6']);

    $captured = bcRun(bcHistory());
    expect(DB::table('better_context_tags')->where('id', 6)->first()->drop_mode)->toBe('full')
        ->and($captured)->toHaveCount(7);
});

it('re-dropping a queued or dropped tag is a no-op', function () {
    config(['better-context.protected_messages' => 0]);
    bcRun(bcHistory());

    expect(bcTool(Reduce::class, ['drop' => '1'])['queued'])->toBe([1])
        ->and(bcTool(Reduce::class, ['drop' => '1'])['queued'])->toBe([])
        ->and(bcTool(Reduce::class, ['drop' => '1'])['already_dropped_or_queued'])->toBe([1]);

    bcRun(bcHistory()); // applies the drop
    expect(bcTool(Reduce::class, ['drop' => '1'])['queued'])->toBe([])
        ->and(bcTool(Expand::class, ['tag' => 1])['status'])->toBe('dropped')
        ->and(bcTool(Expand::class, ['tag' => 1])['content'])->toBe('hello there unique-alpha');
});

it('Scope is a scoped binding shared within a request', function () {
    expect(app(Scope::class))->toBe(app(Scope::class));
    $first = app(Scope::class);
    app()->forgetScopedInstances();
    expect(app(Scope::class))->not->toBe($first);
});
