<?php

declare(strict_types=1);

use Illuminate\Http\Client\Request;
use Illuminate\Routing\Middleware\SubstituteBindings;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Route;

beforeEach(function () {
    config(['hootery.url' => 'https://hootery.example.com', 'hootery.token' => '1|secret']);
    // One fake for the whole test: each test sets the reply it needs, so no
    // later fake can be shadowed by an earlier, matching one.
    $this->serverReply = Http::response(['accepted' => 1, 'rejected' => 0], 202);
    Http::fake(fn (Request $request) => is_callable($this->serverReply) ? ($this->serverReply)($request) : $this->serverReply);

    Route::get('/tournaments/{tournament}', fn (string $tournament) => "Tournament {$tournament}")->name('tournaments.show');
    Route::post('/orders', fn () => response('Created', 201));
});

/**
 * The signals of the one ingest post the agent made.
 *
 * @return list<array<string, mixed>>
 */
function sentSignals(): array
{
    $posts = Http::recorded(fn (Request $request): bool => str_ends_with($request->url(), '/api/ingest'));

    expect($posts)->toHaveCount(1);

    return $posts->first()[0]->data()['signals'];
}

it('sends one request signal after each request, with the token', function () {
    $this->get('/tournaments/17')->assertOk();

    Http::assertSent(fn (Request $request): bool => $request->method() === 'POST'
        && $request->url() === 'https://hootery.example.com/api/ingest'
        && $request->hasHeader('Authorization', 'Bearer 1|secret')
        && $request->hasHeader('Accept', 'application/json'));

    expect(sentSignals())->toHaveCount(1);
});

it('posts a request as the envelope, with its fields in the payload', function () {
    $this->get('/tournaments/17')->assertOk();

    expect(array_keys(sentSignals()[0]))->toEqualCanonicalizing(['type', 'trace_id', 'occurred_at', 'payload'])
        ->and(array_keys(sentSignals()[0]['payload']))->toEqualCanonicalizing([
            'method', 'path', 'status_code', 'duration_ms', 'url_path', 'route_name', 'route_action', 'peak_memory_bytes',
        ]);
});

it('adds the positions it would mask to the payload of a request no route matched while masking is off', function () {
    config(['hootery.mask' => false]);

    $this->get('/score/123')->assertNotFound();

    expect(array_keys(sentSignals()[0]))->toEqualCanonicalizing(['type', 'trace_id', 'occurred_at', 'payload'])
        ->and(array_keys(sentSignals()[0]['payload']))->toEqualCanonicalizing([
            'method', 'path', 'status_code', 'duration_ms', 'url_path', 'masked_segments', 'route_name', 'route_action', 'peak_memory_bytes',
        ]);
});

it('records the route pattern as the path and the real path beside it', function () {
    $this->get('/tournaments/17?invite=secret-token')->assertOk();

    expect(sentSignals()[0])
        ->type->toBe('request')
        ->and(sentSignals()[0]['payload'])
        ->method->toBe('GET')
        ->path->toBe('/tournaments/{tournament}')
        ->status_code->toBe(200)
        ->url_path->toBe('/tournaments/17')
        ->route_name->toBe('tournaments.show');
});

it('never sends the query string', function () {
    $this->get('/tournaments/17?invite=secret-token')->assertOk();

    expect(json_encode(sentSignals()))->not->toContain('secret-token');
});

it('groups the requests no route matched under one path, with their real path cleaned to plain words', function (string $path, string $expected) {
    $this->get($path)->assertNotFound();

    expect(sentSignals()[0]['payload'])
        ->path->toBe('(no route)')
        ->status_code->toBe(404)
        ->url_path->toBe($expected)
        ->route_name->toBeNull()
        ->route_action->toBeNull()
        ->and(sentSignals()[0]['payload'])->not->toHaveKey('masked_segments');
})->with([
    'a probed file' => ['/wp-login.php', '/wp-login.php'],
    'a slug' => ['/blog/how-to-install-laravel', '/blog/how-to-install-laravel'],
    'a dotfile' => ['/.env', '/.env'],
    'a dotfolder' => ['/.git/config', '/.git/config'],
    'an id and a token' => ['/score/123/aZ9kQ7xLmP2vR8tY4wN6bC1dF3gH5jK0sE', '/score/{*}/{*}'],
    'capitals' => ['/users/42/Edit', '/users/{*}/{*}'],
    'digits in a file name' => ['/backup2024.zip', '/{*}'],
    'a jwt' => ['/auth/eyJhbGciOiJIUzI1NiJ9.eyJzdWIiOiIxIn0.SflKxwRJSMeKKF2QT4fwpM', '/auth/{*}'],
    'a lowercase word longer than any real one' => ['/abcdefghijklmnopqrstu', '/{*}'],
    'an encoded value' => ['/files/my%20report', '/files/{*}'],
]);

it('never sends what it cleaned out of a request no route matched', function () {
    $this->get('/score/123/aZ9kQ7xLmP2vR8tY4wN6bC1dF3gH5jK0sE')->assertNotFound();

    expect(json_encode(sentSignals()))->not->toContain('aZ9kQ7xLmP2vR8tY4wN6bC1dF3gH5jK0sE');
});

it('treats a request caught by the fallback route as one no route matched', function () {
    Route::fallback(fn () => response('Not here', 404))->name('fallback');

    $this->get('/score/123/aZ9kQ7xLmP2vR8tY4wN6bC1dF3gH5jK0sE')->assertNotFound();

    expect(sentSignals()[0]['payload'])
        ->path->toBe('(no route)')
        ->url_path->toBe('/score/{*}/{*}')
        ->route_name->toBeNull();
});

it('sends the raw path of a request no route matched, with the segments it would clean, while masking is off', function () {
    config(['hootery.mask' => false]);

    $this->get('/score/123/aZ9kQ7xLmP2vR8tY4wN6bC1dF3gH5jK0sE')->assertNotFound();

    expect(sentSignals()[0]['payload'])
        ->path->toBe('(no route)')
        ->url_path->toBe('/score/123/aZ9kQ7xLmP2vR8tY4wN6bC1dF3gH5jK0sE')
        ->masked_segments->toBe([1, 2]);
});

it('still masks a secret route parameter while masking is off', function () {
    config(['hootery.mask' => false]);
    Route::get('/reset-password/{token}', fn () => 'reset');

    $this->get('/reset-password/live-reset-token-123')->assertOk();

    expect(sentSignals()[0]['payload'])
        ->url_path->toBe('/reset-password/{token}')
        ->and(sentSignals()[0]['payload'])->not->toHaveKey('masked_segments');
});

it('cleans the real path of a route whose parameter takes slashes, as it does for one no route matched', function () {
    Route::get('/app/{any}', fn () => 'app')->where('any', '.*')->name('app');

    $this->get('/app/reset/AbCdEf123secret')->assertOk();

    expect(sentSignals()[0]['payload'])
        ->path->toBe('/app/{any}')
        ->url_path->toBe('/app/reset/{*}')
        ->route_name->toBe('app')
        ->and(sentSignals()[0]['payload'])->not->toHaveKey('masked_segments');
});

it('sends a route parameter that cannot take slashes as it is', function () {
    Route::get('/codes/{code}', fn () => 'code')->where('code', '[A-Za-z0-9]+');

    $this->get('/codes/AbC123')->assertOk();

    expect(sentSignals()[0]['payload']['url_path'])->toBe('/codes/AbC123');
});

it('records the status code and method of any request', function () {
    $this->post('/orders')->assertCreated();

    expect(sentSignals()[0]['payload'])
        ->method->toBe('POST')
        ->path->toBe('/orders')
        ->status_code->toBe(201);
});

it('records when the request started, in UTC with microseconds, and how long it took', function () {
    $this->travelTo('2026-11-26 12:00:00.123456');

    $this->get('/tournaments/17')->assertOk();

    $signal = sentSignals()[0];
    expect($signal['occurred_at'])->toBe('2026-11-26T12:00:00.123456Z')
        ->and($signal['payload']['duration_ms'])->toBeInt()->toBeGreaterThanOrEqual(0)
        ->and($signal['payload']['peak_memory_bytes'])->toBeInt()->toBeGreaterThan(0);
});

it('sends nothing while the agent is not enabled', function (array $config) {
    config($config);

    $this->get('/tournaments/17')->assertOk();

    Http::assertNothingSent();
})->with([
    'switched off' => [['hootery.enabled' => false]],
    'no url' => [['hootery.url' => null]],
    'no token' => [['hootery.token' => null]],
]);

it('keeps the app working when the server cannot be reached', function () {
    $this->serverReply = Http::failedConnection();

    $this->get('/tournaments/17')->assertOk()->assertSee('Tournament 17');
});

it('keeps the app working when the server answers with an error', function (int $status) {
    $this->serverReply = Http::response('Nope', $status);

    $this->get('/tournaments/17')->assertOk();

    expect(Http::recorded())->toHaveCount(1);
})->with([429, 500, 503]);

it('logs a refused send with its status, so a wrong token shows up in the app log', function () {
    Log::spy();
    $this->serverReply = Http::response(['message' => 'Unauthenticated.'], 401);

    $this->get('/tournaments/17')->assertOk();

    Log::shouldHaveReceived('error')->once()->withArgs(fn (string $message, array $context): bool => $message === 'Hootery agent could not deliver signals'
        && $context['status'] === 401
        && $context['url'] === 'https://hootery.example.com/api/ingest');
});

it('logs a server it cannot reach', function () {
    Log::spy();
    $this->serverReply = Http::failedConnection();

    $this->get('/tournaments/17')->assertOk();

    Log::shouldHaveReceived('error')->once()->withArgs(fn (string $message, array $context): bool => $message === 'Hootery agent could not deliver signals'
        && $context['status'] === null
        && $context['error'] !== '');
});

it('logs a failing send at most once every ten minutes', function () {
    Log::spy();
    $this->serverReply = Http::response('Nope', 500);

    $this->get('/tournaments/17');
    $this->get('/tournaments/18');
    Log::shouldHaveReceived('error')->once();

    $this->travel(601)->seconds();
    $this->get('/tournaments/19');
    Log::shouldHaveReceived('error')->twice();
});

it('logs nothing when the send succeeds', function () {
    Log::spy();

    $this->get('/tournaments/17')->assertOk();

    Log::shouldNotHaveReceived('warning');
    Log::shouldNotHaveReceived('error');
});

it('measures how long the request took', function () {
    // Frozen, so only the 250 ms the route travels counts, never real time.
    $this->freezeTime();
    Route::get('/slow', function () {
        test()->travel(250)->milliseconds();

        return 'ok';
    });

    $this->get('/slow')->assertOk();

    expect(sentSignals()[0]['payload']['duration_ms'])->toBe(250);
});

it('reports the peak memory of this request, not of the whole worker', function () {
    Route::get('/heavy', function () {
        $large = str_repeat('x', 16 * 1024 * 1024);

        return (string) strlen($large);
    });
    memory_reset_peak_usage();

    $this->get('/heavy')->assertOk();
    $this->get('/tournaments/17')->assertOk();

    $posts = Http::recorded(fn (Request $request): bool => str_ends_with($request->url(), '/api/ingest'));
    $heavyPeak = $posts[0][0]->data()['signals'][0]['payload']['peak_memory_bytes'];
    $lightPeak = $posts[1][0]->data()['signals'][0]['payload']['peak_memory_bytes'];
    expect($heavyPeak)->toBeGreaterThan(16 * 1024 * 1024)
        ->and($lightPeak)->toBeLessThan($heavyPeak);
});

it('masks secrets carried in the path, such as a password reset token', function () {
    Route::get('/reset-password/{token}', fn () => 'reset');
    Route::get('/invites/{invite}/accept/{signature}', fn () => 'accept');

    $this->get('/reset-password/live-reset-token-123')->assertOk();
    $this->get('/invites/7/accept/abc-signature')->assertOk();

    $posts = Http::recorded(fn (Request $request): bool => str_ends_with($request->url(), '/api/ingest'));
    expect($posts[0][0]->data()['signals'][0]['payload']['url_path'])->toBe('/reset-password/{token}')
        ->and($posts[1][0]->data()['signals'][0]['payload']['url_path'])->toBe('/invites/7/accept/{signature}')
        ->and(json_encode($posts->map(fn ($post) => $post[0]->data())->all()))->not->toContain('live-reset-token-123')->not->toContain('abc-signature');
});

it('cuts a path longer than the server accepts', function () {
    Route::get('/'.str_repeat('a', 3000), fn () => 'ok');

    $this->get('/'.str_repeat('a', 3000))->assertOk();

    expect(mb_strlen(sentSignals()[0]['payload']['path']))->toBe(2048)
        ->and(mb_strlen(sentSignals()[0]['payload']['url_path']))->toBe(2048);
});

it('logs a send that fails for any other reason', function () {
    Log::spy();
    $this->serverReply = fn () => throw new RuntimeException('A host middleware broke');

    $this->get('/tournaments/17')->assertOk();

    Log::shouldHaveReceived('error')->once()->withArgs(fn (string $message, array $context): bool => $message === 'Hootery agent could not deliver signals'
        && $context['error'] === 'A host middleware broke');
});

it('masks a secret route parameter even when route binding turned it into an object', function () {
    Route::bind('token', fn (string $value): object => (object) ['value' => $value]);
    Route::get('/magic/{token}', fn () => 'in')->middleware(SubstituteBindings::class);

    $this->get('/magic/live-magic-token')->assertOk();

    expect(sentSignals()[0]['payload']['url_path'])->toBe('/magic/{token}')
        ->and(json_encode(sentSignals()))->not->toContain('live-magic-token');
});

it('logs signals the server rejected, with its reasons, so a drifted clock shows up in the app log', function () {
    Log::spy();
    $this->serverReply = Http::response(['accepted' => 0, 'rejected' => 1, 'errors' => ['0' => ['occurred_at' => ['The signals.0.occurred_at field must be a date after or equal to -7 days.']]]], 202);

    $this->get('/tournaments/17')->assertOk();

    Log::shouldHaveReceived('error')->once()->withArgs(fn (string $message, array $context): bool => $message === 'Hootery server rejected signals'
        && $context['rejected'] === 1
        && isset($context['errors']['0']['occurred_at']));
});

it('skips the request signal of an ignored path, by default Laravel Boost\'s dev tool', function () {
    Route::post('/_boost/browser-logs', fn () => 'logged');

    $this->post('/_boost/browser-logs')->assertOk();

    Http::assertNothingSent();
});

it('skips the paths listed in the config', function () {
    config(['hootery.ignore_paths' => ['health', 'internal/*']]);
    Route::get('/health', fn () => 'ok');
    Route::get('/internal/metrics', fn () => 'ok');

    $this->get('/health')->assertOk();
    $this->get('/internal/metrics')->assertOk();
    $this->get('/tournaments/17')->assertOk();

    expect(sentSignals())->toHaveCount(1)
        ->and(sentSignals()[0]['payload']['path'])->toBe('/tournaments/{tournament}');
});

it('still sends an exception that happened during an ignored request', function () {
    config(['hootery.ignore_paths' => ['health']]);
    Route::get('/health', fn () => throw new RuntimeException('Health check broke'));

    $this->get('/health')->assertServerError();

    expect(sentSignals())->toHaveCount(1)
        ->and(sentSignals()[0]['type'])->toBe('exception')
        ->and(sentSignals()[0]['payload']['message'])->toBe('Health check broke');
});

it('masks only the secret parameter, wherever its value appears elsewhere in the path', function (string $route, string $path, string $expected) {
    Route::get($route, fn () => 'ok');

    $this->get($path)->assertOk();

    expect(sentSignals()[0]['payload']['url_path'])->toBe($expected);
})->with([
    'value inside another segment' => ['/r/{slug}/{token}', '/r/abc/ab', '/r/abc/{token}'],
    'same value in a plain parameter' => ['/teams/{team}/join/{token}', '/teams/42/join/42', '/teams/42/join/{token}'],
    'secret not after a slash' => ['/dl/t-{token}', '/dl/t-live-download-token', '/dl/t-{token}'],
    'optional secret left out' => ['/share/{id}/{key?}', '/share/9', '/share/9'],
]);

it('leaves the work done after the response out of the duration', function () {
    $this->freezeTime();
    Route::get('/slow', function () {
        test()->travel(250)->milliseconds();

        return 'ok';
    });
    app()->terminating(fn () => test()->travel(1000)->milliseconds());

    $this->get('/slow')->assertOk();

    expect(sentSignals()[0]['payload']['duration_ms'])->toBe(250);
});

it('never follows a redirect, so the token goes to the configured server only', function () {
    Log::spy();
    $this->serverReply = fn (Request $request) => str_starts_with($request->url(), 'https://hootery.example.com')
        ? Http::response('', 301, ['Location' => 'https://elsewhere.example.com/api/ingest'])
        : Http::response(['accepted' => 1, 'rejected' => 0], 202);

    $this->get('/tournaments/17')->assertOk();

    expect(Http::recorded())->toHaveCount(1);
    Log::shouldHaveReceived('error')->once()->withArgs(fn (string $message, array $context): bool => $message === 'Hootery agent could not deliver signals'
        && $context['status'] === 301);
});

it('logs a reply that is not the ingest answer, such as a wrong host answering with a page', function () {
    Log::spy();
    $this->serverReply = Http::response('<html>Welcome</html>', 200);

    $this->get('/tournaments/17')->assertOk();

    Log::shouldHaveReceived('error')->once()->withArgs(fn (string $message, array $context): bool => $message === 'Hootery agent could not deliver signals'
        && $context['status'] === 200);
});

it('skips Laravel\'s health check by default, as uptime probes would flood the dashboard', function () {
    Route::get('/up', fn () => 'ok');

    $this->get('/up')->assertOk();

    Http::assertNothingSent();
});

it('keeps the real path as it came when no parameter looks secret', function (string $route, string $path, string $expected) {
    Route::get($route, fn () => 'ok')->defaults('lang', 'en');

    $this->get($path)->assertOk();

    expect(sentSignals()[0]['payload']['url_path'])->toBe($expected);
})->with([
    'encoded value' => ['/files/{name}', '/files/my%20report', '/files/my%20report'],
    'default for a left-out parameter' => ['/docs/{lang?}', '/docs', '/docs'],
]);
