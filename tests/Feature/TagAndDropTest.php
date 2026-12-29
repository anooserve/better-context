<?php

use Anooserve\BetterContext\Middleware\TagAndDrop;
use Anooserve\BetterContext\Store;
use Illuminate\Support\Facades\DB;
use Laravel\Ai\Gateway\StepResponse;
use Laravel\Ai\Messages\AssistantMessage;
use Laravel\Ai\Messages\UserMessage;
use Laravel\Ai\PendingStep;
use Laravel\Ai\Responses\Data\FinishReason;
use Laravel\Ai\Responses\Data\Meta;
use Laravel\Ai\Responses\Data\TextUsage;

function makeStep(array $messages): PendingStep
{
    return new PendingStep(
        number: 0,
        isFinalStep: true,
        provider: 'openai',
        model: 'test-model',
        instructions: 'Be helpful.',
        messages: $messages,
        tools: [],
        schema: null,
        options: null,
        invocationId: 'inv-1',
    );
}

function makeResponse(string $text): StepResponse
{
    return new StepResponse(
        text: $text,
        toolCalls: [],
        finishReason: FinishReason::Stop,
        usage: new TextUsage,
        meta: new Meta('openai', 'test-model'),
    );
}

it('tags user and assistant text on the step copy only', function () {
    $original = [new UserMessage('hello there'), new AssistantMessage('hi back')];
    $captured = null;

    $middleware = app(TagAndDrop::class);
    $result = $middleware->handle(makeStep($original), function ($step) use (&$captured) {
        $captured = $step->messages;

        return new \Laravel\Ai\Gateway\StepResult(makeResponse('done'));
    });

    expect($captured[0]->content)->toStartWith('§1§ hello there')
        ->and($captured[1]->content)->toStartWith('§2§ hi back')
        // Inputs are never mutated.
        ->and($original[0]->content)->toBe('hello there')
        ->and($original[1]->content)->toBe('hi back');

    // Originals persisted for later expansion.
    $rows = DB::table('better_context_tags')->orderBy('id')->get();
    expect($rows)->toHaveCount(2)
        ->and($rows[0]->original)->toBe('hello there')
        ->and($rows[0]->scope)->toBe('inv-1');
});

it('is idempotent across steps and strips echoed markers from the response', function () {
    $messages = [new UserMessage('hello there')];
    $seen = [];

    $middleware = app(TagAndDrop::class);
    $next = function ($step) use (&$seen) {
        $seen[] = $step->messages[0]->content;

        return new \Laravel\Ai\Gateway\StepResult(makeResponse('§1§ echoing a marker'));
    };

    $middleware->handle(makeStep($messages), $next);
    $result = $middleware->handle(makeStep($messages), $next);

    expect($seen)->toBe(['§1§ hello there', '§1§ hello there'])
        ->and(DB::table('better_context_tags')->count())->toBe(1)
        ->and($result->response()->text)->toBe('echoing a marker');
});

it('tags generic Message instances from the conversation store', function () {
    $messages = [new \Laravel\Ai\Messages\Message('user', 'stored user turn'), new \Laravel\Ai\Messages\Message('assistant', 'stored assistant turn')];
    $captured = null;

    app(\Anooserve\BetterContext\Middleware\TagAndDrop::class)->handle(makeStep($messages), function ($step) use (&$captured) {
        $captured = $step->messages;

        return new \Laravel\Ai\Gateway\StepResult(makeResponse('ok'));
    });

    expect($captured[0])->toBeInstanceOf(\Laravel\Ai\Messages\UserMessage::class)
        ->and($captured[0]->content)->toBe('§1§ stored user turn')
        ->and($captured[1])->toBeInstanceOf(\Laravel\Ai\Messages\AssistantMessage::class)
        ->and($captured[1]->content)->toBe('§2§ stored assistant turn');
});

it('strips markers from streamed TextDelta events, even split across deltas', function () {
    $middleware = app(\Anooserve\BetterContext\Middleware\TagAndDrop::class);

    $result = $middleware->handle(makeStep([new UserMessage('hello')]), function ($step) {
        $gen = (function () {
            yield new \Laravel\Ai\Streaming\Events\StreamStart('s1', 'openai', 'test-model', 1);
            yield new \Laravel\Ai\Streaming\Events\TextDelta('d1', 'm1', '§1', 1);
            yield new \Laravel\Ai\Streaming\Events\TextDelta('d2', 'm1', '§ hello §2§ ', 2);
            yield new \Laravel\Ai\Streaming\Events\TextDelta('d3', 'm1', 'world §3', 3);
            yield new \Laravel\Ai\Streaming\Events\TextDelta('d4', 'm1', '§ tail', 4);
            yield new \Laravel\Ai\Streaming\Events\ReasoningDelta('r1', 'r1', '§1§ thinking', 5);

            return makeResponse('§1§ resolved too');
        })();

        return new \Laravel\Ai\Gateway\StepResult($gen);
    });

    $text = [];
    $reasoning = [];
    foreach ($result as $event) {
        if ($event instanceof \Laravel\Ai\Streaming\Events\TextDelta) {
            $text[] = $event->delta;
        } elseif ($event instanceof \Laravel\Ai\Streaming\Events\ReasoningDelta) {
            $reasoning[] = $event->delta;
        }
    }

    expect(implode('', $text))->toBe('hello world tail')
        ->and(implode('', $reasoning))->toBe('thinking')
        ->and($result->response()->text)->toBe('resolved too');
});

it('trait registers the middleware', function () {
    $agent = new class implements \Laravel\Ai\Contracts\Agent {
        use \Laravel\Ai\Promptable, \Anooserve\BetterContext\BetterContext;

        public function instructions(): string
        {
            return 'Be helpful.';
        }
    };

    expect($agent->middleware())->toBe([TagAndDrop::class]);
});
