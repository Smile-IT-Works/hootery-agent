<?php

declare(strict_types=1);

use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Siw\HooteryAgent\Jobs\SendEvent;

beforeEach(function () {
    config(['hootery.url' => 'https://hootery.example.com', 'hootery.token' => '1|secret']);
});

/**
 * The job as a worker runs it on the given attempt, with its queue
 * interactions (release, fail, delete) recorded instead of performed.
 */
function sendEventOnAttempt(int $attempt = 1): SendEvent
{
    $job = (new SendEvent('019b0a52-7c1e-7000-8000-000000000000', 'user.registered', '2026-12-10T12:00:00.123456Z'))
        ->withFakeQueueInteractions();
    $job->job->attempts = $attempt;

    app()->call($job->handle(...));

    return $job;
}

it('retries five times at most, backing off from ten seconds to fifteen minutes', function () {
    $job = new SendEvent('019b0a52-7c1e-7000-8000-000000000000', 'user.registered', '2026-12-10T12:00:00.123456Z');

    expect($job->tries)->toBe(5)
        ->and($job->backoff)->toBe([10, 60, 300, 900]);
});

it('posts the event to the ingest door with the token and is done', function () {
    Log::spy();
    Http::fake(['*' => Http::response(['accepted' => 1, 'rejected' => 0], 202)]);

    $job = sendEventOnAttempt();

    Http::assertSent(fn (Request $request): bool => $request->method() === 'POST'
        && $request->url() === 'https://hootery.example.com/api/ingest'
        && $request->hasHeader('Authorization', 'Bearer 1|secret')
        && $request->hasHeader('Accept', 'application/json')
        && $request->data() === ['signals' => [[
            'type' => 'event',
            'uuid' => '019b0a52-7c1e-7000-8000-000000000000',
            'name' => 'user.registered',
            'occurred_at' => '2026-12-10T12:00:00.123456Z',
        ]]]);
    $job->assertNotReleased()->assertNotFailed();
    Log::shouldNotHaveReceived('warning');
});

it('retries a send that may pass later, after the backoff of its attempt', function (Closure $reply, int $attempt, int $delay) {
    Log::spy();
    Http::fake(['*' => $reply]);

    sendEventOnAttempt($attempt)->assertReleased($delay)->assertNotFailed();

    Log::shouldNotHaveReceived('warning');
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

it('drops the event quietly after the last attempt, with a log line instead of a failed job', function () {
    Log::spy();
    Http::fake(['*' => Http::response('Nope', 500)]);

    sendEventOnAttempt(5)->assertNotReleased()->assertNotFailed();

    Log::shouldHaveReceived('warning')->once()->withArgs(fn (string $message, array $context): bool => $message === 'Hootery agent could not deliver signals'
        && $context['status'] === 500);
});

it('logs the drop of a send that fails when it runs without a queue job, since nothing could release it', function (Closure $reply) {
    Log::spy();
    Http::fake(['*' => $reply]);

    $job = new SendEvent('019b0a52-7c1e-7000-8000-000000000000', 'user.registered', '2026-12-10T12:00:00.123456Z');
    app()->call($job->handle(...));

    Log::shouldHaveReceived('warning')->once()->withArgs(fn (string $message): bool => $message === 'Hootery agent could not deliver signals');
})->with([
    'a server error' => [fn () => Http::response('Nope', 500)],
    'an unreachable server' => [fn () => Http::failedConnection()],
]);

it('never retries a send the server refused, and logs it', function (int $status) {
    Log::spy();
    Http::fake(['*' => Http::response(['message' => 'No.'], $status)]);

    sendEventOnAttempt()->assertNotReleased()->assertNotFailed();

    Log::shouldHaveReceived('warning')->once()->withArgs(fn (string $message, array $context): bool => $message === 'Hootery agent could not deliver signals'
        && $context['status'] === $status);
})->with([401, 422]);

it('never retries an event the server rejected, and logs its reasons', function () {
    Log::spy();
    Http::fake(['*' => Http::response(['accepted' => 0, 'rejected' => 1, 'errors' => ['0.name' => ['Invalid.']]], 202)]);

    sendEventOnAttempt()->assertNotReleased()->assertNotFailed();

    Log::shouldHaveReceived('warning')->once()->withArgs(fn (string $message, array $context): bool => $message === 'Hootery server rejected signals'
        && $context['rejected'] === 1);
});

it('sends nothing once the agent was switched off before the job ran', function () {
    Http::fake();
    config(['hootery.enabled' => false]);

    sendEventOnAttempt()->assertNotReleased()->assertNotFailed();

    Http::assertNothingSent();
});

it('waits for the server as long as the event timeout allows, not the request budget', function () {
    config(['hootery.event_timeout' => 2.5]);
    $options = [];
    Http::fake(function (Request $request, array $sent) use (&$options) {
        $options = $sent;

        return Http::response(['accepted' => 1, 'rejected' => 0], 202);
    });

    sendEventOnAttempt();

    expect($options['timeout'])->toBe(2.5)
        ->and($options['connect_timeout'])->toBe(2.5);
});
