<?php

declare(strict_types=1);

use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Siw\HooteryAgent\Jobs\SendSignals;

beforeEach(function () {
    config(['hootery.url' => 'https://hootery.example.com', 'hootery.token' => '1|secret']);
});

/**
 * Two event signals as the agent buffers them.
 *
 * @return list<array<string, mixed>>
 */
function eventSignals(): array
{
    return [
        [
            'type' => 'event',
            'trace_id' => '019b0a52-7c1e-7000-8000-00000000000a',
            'occurred_at' => '2026-12-10T12:00:00.123456Z',
            'payload' => ['uuid' => '019b0a52-7c1e-7000-8000-000000000000', 'name' => 'GameUpdated'],
        ],
        [
            'type' => 'event',
            'trace_id' => null,
            'occurred_at' => '2026-12-10T12:00:01.000000Z',
            'payload' => ['uuid' => '019b0a52-7c1e-7000-8000-000000000001', 'name' => 'Admin\TeamSaved'],
        ],
    ];
}

/**
 * The job as a worker runs it on the given attempt, with its queue
 * interactions (release, fail, delete) recorded instead of performed.
 */
function sendSignalsOnAttempt(int $attempt = 1): SendSignals
{
    $job = (new SendSignals(eventSignals()))->withFakeQueueInteractions();
    $job->job->attempts = $attempt;

    app()->call($job->handle(...));

    return $job;
}

it('retries five times at most, backing off from ten seconds to fifteen minutes', function () {
    $job = new SendSignals(eventSignals());

    expect($job->tries)->toBe(5)
        ->and($job->backoff)->toBe([10, 60, 300, 900]);
});

it('posts its whole list to the ingest door in one request, with the token, and is done', function () {
    Log::spy();
    Http::fake(['*' => Http::response(['accepted' => 2, 'rejected' => 0], 202)]);

    $job = sendSignalsOnAttempt();

    Http::assertSentCount(1);
    Http::assertSent(fn (Request $request): bool => $request->method() === 'POST'
        && $request->url() === 'https://hootery.example.com/api/ingest'
        && $request->hasHeader('Authorization', 'Bearer 1|secret')
        && $request->hasHeader('Accept', 'application/json')
        && $request->data() === ['signals' => eventSignals()]);
    $job->assertNotReleased()->assertNotFailed();
    Log::shouldNotHaveReceived('warning');
    Log::shouldNotHaveReceived('error');
});

it('retries a send that may pass later, after the backoff of its attempt, and logs the attempt as a warning', function (Closure $reply, int $attempt, int $delay) {
    Log::spy();
    Http::fake(['*' => $reply]);

    sendSignalsOnAttempt($attempt)->assertReleased($delay)->assertNotFailed();

    Log::shouldNotHaveReceived('error');
    Log::shouldHaveReceived('warning')->once()->withArgs(fn (string $message, array $context): bool => $message === 'Hootery agent will retry delivering signals'
        && array_keys($context) === ['url', 'status', 'error', 'attempt']
        && $context['url'] === 'https://hootery.example.com/api/ingest'
        && $context['attempt'] === $attempt);
})->with([
    'a server error' => [fn () => Http::response('Nope', 500)],
    'an unavailable server' => [fn () => Http::response('Nope', 503)],
    'a rate limit' => [fn () => Http::response('Slow down', 429)],
    'an unreachable server' => [fn () => Http::failedConnection()],
])->with([
    'the first attempt' => [1, 10],
    'the second attempt' => [2, 60],
    'the third attempt' => [3, 300],
    'the fourth attempt' => [4, 900],
]);

it('logs retried attempts at most once every ten minutes', function () {
    Log::spy();
    Http::fake(['*' => Http::response('Nope', 500)]);

    sendSignalsOnAttempt(1);
    sendSignalsOnAttempt(2);

    Log::shouldHaveReceived('warning')->once();
});

it('drops the signals after the last attempt, with an error in the log instead of a failed job', function () {
    Log::spy();
    Http::fake(['*' => Http::response('Nope', 500)]);

    sendSignalsOnAttempt(5)->assertNotReleased()->assertNotFailed();

    Log::shouldNotHaveReceived('warning');
    Log::shouldHaveReceived('error')->once()->withArgs(fn (string $message, array $context): bool => $message === 'Hootery agent could not deliver signals'
        && $context['status'] === 500);
});

it('logs the drop of a send that fails when it runs without a queue job, since nothing could release it', function (Closure $reply) {
    Log::spy();
    Http::fake(['*' => $reply]);

    $job = new SendSignals(eventSignals());
    app()->call($job->handle(...));

    Log::shouldHaveReceived('error')->once()->withArgs(fn (string $message): bool => $message === 'Hootery agent could not deliver signals');
})->with([
    'a server error' => [fn () => Http::response('Nope', 500)],
    'an unreachable server' => [fn () => Http::failedConnection()],
]);

it('never retries a send the server refused, and logs it', function (int $status) {
    Log::spy();
    Http::fake(['*' => Http::response(['message' => 'No.'], $status)]);

    sendSignalsOnAttempt()->assertNotReleased()->assertNotFailed();

    Log::shouldHaveReceived('error')->once()->withArgs(fn (string $message, array $context): bool => $message === 'Hootery agent could not deliver signals'
        && $context['status'] === $status);
})->with([401, 422]);

it('never retries signals the server rejected, and logs its reasons', function () {
    Log::spy();
    Http::fake(['*' => Http::response(['accepted' => 1, 'rejected' => 1, 'errors' => ['1' => ['payload.name' => ['Invalid.']]]], 202)]);

    sendSignalsOnAttempt()->assertNotReleased()->assertNotFailed();

    Log::shouldHaveReceived('error')->once()->withArgs(fn (string $message, array $context): bool => $message === 'Hootery server rejected signals'
        && $context['rejected'] === 1);
});

it('never throws on a worker when the log is down as well', function (string $level, Closure $reply) {
    Log::shouldReceive($level)->atLeast()->once()->andThrow(new RuntimeException('The log is down'));
    Http::fake(['*' => $reply]);

    sendSignalsOnAttempt()->assertNotFailed();
})->with([
    'a refused send' => ['error', fn () => Http::response(['message' => 'No.'], 401)],
    'a retried send' => ['warning', fn () => Http::response('Nope', 500)],
    'rejected signals' => ['error', fn () => Http::response(['accepted' => 1, 'rejected' => 1, 'errors' => []], 202)],
]);

it('never throws on a worker when a setting is broken, and keeps the signals for a retry', function () {
    Log::spy();
    Http::fake();
    config(['hootery.enabled' => 'not-a-boolean']);

    sendSignalsOnAttempt()->assertReleased(10)->assertNotFailed();

    Http::assertNothingSent();
});

it('sends nothing once the agent was switched off before the job ran', function () {
    Http::fake();
    config(['hootery.enabled' => false]);

    sendSignalsOnAttempt()->assertNotReleased()->assertNotFailed();

    Http::assertNothingSent();
});

it('waits for the server as long as the event timeout allows, not the request budget', function () {
    config(['hootery.event_timeout' => 2.5]);
    $options = [];
    Http::fake(function (Request $request, array $sent) use (&$options) {
        $options = $sent;

        return Http::response(['accepted' => 2, 'rejected' => 0], 202);
    });

    sendSignalsOnAttempt();

    expect($options['timeout'])->toBe(2.5)
        ->and($options['connect_timeout'])->toBe(2.5);
});
