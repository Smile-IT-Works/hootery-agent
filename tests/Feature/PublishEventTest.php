<?php

declare(strict_types=1);

use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Siw\HooteryAgent\Facades\Hootery;
use Siw\HooteryAgent\Jobs\SendEvent;

beforeEach(function () {
    config(['hootery.url' => 'https://hootery.example.com', 'hootery.token' => '1|secret']);
});

it('queues one job carrying the name, a uuid and the moment of the call', function () {
    Queue::fake();
    $this->travelTo('2026-12-10 12:00:00.123456');

    Hootery::event('user.registered');

    Queue::assertPushed(SendEvent::class, 1);
    Queue::assertPushed(SendEvent::class, fn (SendEvent $job): bool => $job->name === 'user.registered'
        && Str::isUuid($job->uuid)
        && $job->occurredAt === '2026-12-10T12:00:00.123456Z');
});

it('gives every event its own uuid', function () {
    Queue::fake();

    Hootery::event('user.registered');
    Hootery::event('user.registered');

    expect(Queue::pushed(SendEvent::class)->map->uuid->unique())->toHaveCount(2);
});

it('queues the job on the configured queue, or on the app default without one', function (?string $queue) {
    Queue::fake();
    config(['hootery.queue' => $queue]);

    Hootery::event('user.registered');

    Queue::assertPushed(SendEvent::class, fn (SendEvent $job): bool => $job->queue === $queue);
})->with([
    'a named queue' => ['hootery'],
    'the app default' => [null],
]);

it('queues nothing while the agent is not enabled', function (array $config) {
    Queue::fake();
    config($config);

    Hootery::event('user.registered');

    Queue::assertNothingPushed();
})->with([
    'switched off' => [['hootery.enabled' => false]],
    'no url' => [['hootery.url' => null]],
    'no token' => [['hootery.token' => null]],
]);

it('accepts the names the server accepts', function (string $name) {
    Queue::fake();

    Hootery::event($name);

    Queue::assertPushed(SendEvent::class, fn (SendEvent $job): bool => $job->name === $name);
})->with([
    'dotted' => ['user.registered'],
    'with digits' => ['step2.done'],
    'with a dash and an underscore' => ['post-created.first_time'],
    'a single word' => ['signup'],
    '64 characters' => [str_repeat('a', 64)],
]);

it('drops a name the server would refuse and logs it', function (string $name) {
    Queue::fake();
    Log::spy();

    Hootery::event($name);

    Queue::assertNothingPushed();
    Log::shouldHaveReceived('warning')->once()->withArgs(fn (string $message, array $context): bool => $message === 'Hootery agent dropped an event with an invalid name'
        && $context['name'] === $name);
})->with([
    'empty' => [''],
    'capitals' => ['User.Registered'],
    'a space' => ['user registered'],
    'a doubled separator' => ['user..registered'],
    'a leading separator' => ['.registered'],
    'a trailing separator' => ['registered.'],
    'other characters' => ['user@registered'],
    '65 characters' => [str_repeat('a', 65)],
    'a trailing newline' => ["user.registered\n"],
]);

it('drops a name that is not a string, without throwing', function (mixed $name) {
    Queue::fake();

    Hootery::event($name);

    Queue::assertNothingPushed();
})->with([
    'null' => [null],
    'an array' => [['user.registered']],
]);

it('logs invalid names at most once every ten minutes', function () {
    Queue::fake();
    Log::spy();

    Hootery::event('Bad Name');
    Hootery::event('Other Bad Name');

    Log::shouldHaveReceived('warning')->once();
});

it('sends nothing for an event published in a transaction that rolls back', function () {
    // The real sync queue: the job runs and posts the moment it is pushed,
    // so a post proves the push and its absence proves there was none.
    Http::fake(['*' => Http::response(['accepted' => 1, 'rejected' => 0], 202)]);

    try {
        DB::transaction(function (): void {
            Hootery::event('user.registered');

            throw new RuntimeException('Registration failed');
        });
    } catch (RuntimeException) {
        //
    }

    Http::assertNothingSent();
});

it('sends an event published in a transaction only once it commits', function () {
    Http::fake(['*' => Http::response(['accepted' => 1, 'rejected' => 0], 202)]);

    DB::transaction(function (): void {
        Hootery::event('user.registered');

        Http::assertNothingSent();
    });

    Http::assertSentCount(1);
});

it('posts the event as an event signal on the sync queue', function () {
    Http::fake(['*' => Http::response(['accepted' => 1, 'rejected' => 0], 202)]);
    $this->travelTo('2026-12-10 12:00:00.123456');

    Hootery::event('user.registered');

    Http::assertSent(function (Request $request): bool {
        $signal = $request->data()['signals'][0];

        return $request->url() === 'https://hootery.example.com/api/ingest'
            && $request->hasHeader('Authorization', 'Bearer 1|secret')
            && count($request->data()['signals']) === 1
            && array_keys($signal) === ['type', 'uuid', 'name', 'occurred_at']
            && $signal['type'] === 'event'
            && Str::isUuid($signal['uuid'])
            && $signal['name'] === 'user.registered'
            && $signal['occurred_at'] === '2026-12-10T12:00:00.123456Z';
    });
});

it('never throws into the app when the send fails on the sync queue', function (Closure $reply) {
    Log::spy();
    Http::fake(['*' => $reply]);

    Hootery::event('user.registered');

    Log::shouldHaveReceived('warning')->once()->withArgs(fn (string $message): bool => $message === 'Hootery agent could not deliver signals');
})->with([
    'a server error' => [fn () => Http::response('Nope', 500)],
    'an unreachable server' => [fn () => Http::failedConnection()],
    'a refused token' => [fn () => Http::response(['message' => 'Unauthenticated.'], 401)],
]);

it('never throws into the app when the queue connection does not exist, and logs the lost event', function () {
    Log::spy();
    Http::fake();
    config(['queue.default' => 'missing']);

    Hootery::event('user.registered');

    Http::assertNothingSent();
    Log::shouldHaveReceived('warning')->once()->withArgs(fn (string $message, array $context): bool => $message === 'Hootery agent could not queue an event'
        && filled($context['error']));
});

it('never throws into the app when the queue fails to take the job as the transaction commits, and logs the lost event', function () {
    // The database queue without its jobs table: the connection resolves,
    // and the push fails only once the transaction has committed.
    Log::spy();
    config(['queue.default' => 'database']);

    $registered = DB::transaction(function (): string {
        Hootery::event('user.registered');

        return 'registered';
    });

    expect($registered)->toBe('registered');
    Log::shouldHaveReceived('warning')->once()->withArgs(fn (string $message, array $context): bool => $message === 'Hootery agent could not queue an event'
        && filled($context['error']));
});

it('never throws into the app when a push fails while another connection holds a transaction open', function () {
    // The job is not deferred a second time by the queue, so the failed push
    // is caught here, not thrown by the other connection's commit.
    Log::spy();
    config([
        'queue.default' => 'database',
        'database.connections.other' => config('database.connections.testing'),
    ]);

    DB::connection('other')->beginTransaction();
    DB::transaction(fn () => Hootery::event('user.registered'));
    DB::connection('other')->commit();

    Log::shouldHaveReceived('warning')->once()->withArgs(fn (string $message): bool => $message === 'Hootery agent could not queue an event');
});

it('never throws into the app when the queue connection itself defers pushes until commit', function () {
    // A connection set to after_commit would defer the push into another
    // connection's open transaction; the job opts out, so the failed push is
    // still caught here.
    Log::spy();
    config([
        'queue.default' => 'database',
        'queue.connections.database.after_commit' => true,
        'database.connections.other' => config('database.connections.testing'),
    ]);

    DB::connection('other')->beginTransaction();
    DB::transaction(fn () => Hootery::event('user.registered'));
    DB::connection('other')->commit();

    Log::shouldHaveReceived('warning')->once()->withArgs(fn (string $message): bool => $message === 'Hootery agent could not queue an event');
});

it('never throws into the app when the agent fails before it can push, and logs the lost event', function () {
    Log::spy();
    app()->instance('db.transactions', new class
    {
        public function addCallback(): never
        {
            throw new RuntimeException('Transactions are broken');
        }
    });

    Hootery::event('user.registered');

    Log::shouldHaveReceived('warning')->once()->withArgs(fn (string $message, array $context): bool => $message === 'Hootery agent could not queue an event'
        && $context === ['error' => 'Transactions are broken']);
});

it('logs events that could not be queued at most once every ten minutes', function () {
    Log::spy();
    config(['queue.default' => 'missing']);

    Hootery::event('user.registered');
    Hootery::event('user.registered');

    Log::shouldHaveReceived('warning')->once();
});

it('never throws into the app when the lost event cannot be logged either', function () {
    Log::shouldReceive('warning')->atLeast()->once()->andThrow(new RuntimeException('The log is down'));
    config(['queue.default' => 'missing']);

    Hootery::event('user.registered');
});
