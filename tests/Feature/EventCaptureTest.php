<?php

declare(strict_types=1);

use Illuminate\Contracts\Console\Kernel as ConsoleKernel;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Http\Client\Request;
use Illuminate\Queue\Events\JobProcessed;
use Illuminate\Queue\Events\JobQueued;
use Illuminate\Queue\WorkerOptions;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Siw\HooteryAgent\HooteryAgent;
use Siw\HooteryAgent\Jobs\SendSignals;
use Siw\HooteryAgent\Tests\Concerns\EnablesAgentAtBoot;
use Workbench\App\Events\Admin\TeamSaved;
use Workbench\App\Events\GameUpdated;
use Workbench\App\Events\Zápas;

require_once dirname(__DIR__).'/Fixtures/oddly-named-events.php';

uses(EnablesAgentAtBoot::class);

class EventOutsideTheNamespace {}

/**
 * An app job that dispatches one event, and notes how many posts had gone
 * out by the time its own work was done.
 */
class ScoreGame implements ShouldQueue
{
    use Queueable;

    public static ?int $postsWhenDone = null;

    public function handle(): void
    {
        event(new GameUpdated);

        self::$postsWhenDone = Http::recorded()->count();
    }
}

class ScoreGameAndFail implements ShouldQueue
{
    use Queueable;

    public function handle(): never
    {
        event(new GameUpdated);

        throw new RuntimeException('Scoring failed');
    }
}

/**
 * An app job whose first attempt dispatches one event and throws, and that
 * the queue then keeps for a second attempt.
 */
class ScoreGameAndRetry implements ShouldQueue
{
    use Queueable;

    public int $tries = 2;

    public function handle(): never
    {
        event(new GameUpdated);

        throw new RuntimeException('Scoring failed');
    }
}

class DoNothing implements ShouldQueue
{
    use Queueable;

    public function handle(): void
    {
        //
    }
}

beforeEach(function () {
    Http::fake(fn () => Http::response(['accepted' => 1, 'rejected' => 0], 202));
    ScoreGame::$postsWhenDone = null;

    // Laravel fires CommandStarting and CommandFinished in a test run only
    // once its console kernel is asked to; outside tests it always does.
    app(ConsoleKernel::class)->rerouteSymfonyCommandEvents();
});

/**
 * The signals of every ingest post the agent made, one list per post.
 *
 * @return list<list<array<string, mixed>>>
 */
function ingestPosts(): array
{
    return Http::recorded(fn (Request $request): bool => str_ends_with($request->url(), '/api/ingest'))
        ->map(fn (array $post): array => $post[0]->data()['signals'])
        ->values()
        ->all();
}

/**
 * The posts that carry events, as the SendSignals job makes them.
 *
 * @return list<list<array<string, mixed>>>
 */
function eventPosts(): array
{
    return array_values(array_filter(ingestPosts(), fn (array $signals): bool => $signals[0]['type'] === 'event'));
}

/**
 * Every event signal the agent posted.
 *
 * @return list<array<string, mixed>>
 */
function sentEvents(): array
{
    return array_merge(...eventPosts());
}

/**
 * The names of the events the agent posted, in the order they were sent.
 *
 * @return list<string>
 */
function sentEventNames(): array
{
    return array_column(array_column(sentEvents(), 'payload'), 'name');
}

/**
 * The one request signal the agent posted.
 *
 * @return array<string, mixed>
 */
function sentRequest(): array
{
    $requests = array_values(array_filter(array_merge(...ingestPosts()), fn (array $signal): bool => $signal['type'] === 'request'));

    expect($requests)->toHaveCount(1);

    return $requests[0];
}

/**
 * Run the work inside one web request, from its start to after its response.
 */
function inWebRequest(Closure $work): void
{
    Route::get('/work', function () use ($work) {
        $work();

        return 'done';
    });

    test()->get('/work')->assertOk();
}

/**
 * Switch the app to the database queue, whose jobs wait for a worker.
 */
function useDatabaseQueue(): void
{
    Schema::create('jobs', function (Blueprint $table): void {
        $table->id();
        $table->string('queue')->index();
        $table->longText('payload');
        $table->unsignedTinyInteger('attempts');
        $table->unsignedInteger('reserved_at')->nullable();
        $table->unsignedInteger('available_at');
        $table->unsignedInteger('created_at');
    });

    config(['queue.default' => 'database']);
}

/**
 * Run the next waiting job as a queue worker does, outside any command.
 */
function workNextJob(): void
{
    app('queue.worker')->runNextJob('database', 'default', new WorkerOptions);
}

/**
 * The classes of the jobs waiting on the database queue.
 *
 * @return list<string>
 */
function waitingJobs(): array
{
    return DB::table('jobs')->orderBy('id')->pluck('payload')
        ->map(fn (string $payload): string => json_decode($payload, true)['displayName'])
        ->all();
}

/**
 * The fixture event whose class name has that many characters.
 */
function eventWithNameOf(int $characters): object
{
    $class = collect(get_declared_classes())->first(fn (string $class): bool => str_starts_with($class, 'Workbench\App\Events\EventWithANameAsLong')
        && strlen(class_basename($class)) === $characters);

    return new $class;
}

it('sends an app event dispatched in a web request once, after the response, as an event signal in the envelope', function () {
    $this->travelTo('2026-12-10 12:00:00.123456');
    $postsBeforeResponse = null;

    inWebRequest(function () use (&$postsBeforeResponse): void {
        event(new GameUpdated);

        $postsBeforeResponse = Http::recorded()->count();
    });

    expect($postsBeforeResponse)->toBe(0)
        ->and(eventPosts())->toHaveCount(1)
        ->and(sentEvents())->toHaveCount(1)
        ->and(array_keys(sentEvents()[0]))->toEqualCanonicalizing(['type', 'trace_id', 'occurred_at', 'payload'])
        ->and(array_keys(sentEvents()[0]['payload']))->toEqualCanonicalizing(['uuid', 'name'])
        ->and(sentEvents()[0]['type'])->toBe('event')
        ->and(sentEvents()[0]['occurred_at'])->toBe('2026-12-10T12:00:00.123456Z')
        ->and(sentEvents()[0]['payload']['name'])->toBe('GameUpdated')
        ->and(Str::isUuid(sentEvents()[0]['payload']['uuid']))->toBeTrue();
});

it('posts the events with the token to the ingest door', function () {
    inWebRequest(fn () => event(new GameUpdated));

    Http::assertSent(fn (Request $request): bool => $request->data()['signals'][0]['type'] === 'event'
        && $request->url() === 'https://hootery.example.com/api/ingest'
        && $request->hasHeader('Authorization', 'Bearer 1|secret'));
});

it('never sends anything the event object holds, only the name of its class', function () {
    inWebRequest(fn () => event(new GameUpdated('coach@example.com')));

    expect(sentEvents())->toHaveCount(1)
        ->and(json_encode(ingestPosts()))->not->toContain('coach@example.com');
});

it('names an event by its class relative to the events namespace', function () {
    inWebRequest(fn () => event(new TeamSaved));

    expect(sentEventNames())->toBe(['Admin\TeamSaved']);
});

it('gives an event the trace id of the web request it fires in', function () {
    inWebRequest(fn () => event(new GameUpdated));

    expect(Str::isUuid(sentEvents()[0]['trace_id']))->toBeTrue()
        ->and(sentEvents()[0]['trace_id'])->toBe(sentRequest()['trace_id']);
});

it('starts a new trace id with the next request, even after a request that sent no request signal', function () {
    config(['hootery.ignore_paths' => ['quiet']]);
    Route::get('/quiet', function () {
        event(new GameUpdated);

        return 'done';
    });
    Route::get('/loud', fn () => 'done');

    $this->get('/quiet')->assertOk();
    $this->get('/loud')->assertOk();

    expect(sentEvents())->toHaveCount(1)
        ->and(sentRequest()['trace_id'])->not->toBe(sentEvents()[0]['trace_id']);
});

it('hands the events of a request to one queued job, on the configured queue or on the app default without one', function (?string $queue) {
    Queue::fake();
    config(['hootery.queue' => $queue]);

    inWebRequest(function (): void {
        event(new GameUpdated);
        event(new TeamSaved);
    });

    Queue::assertPushed(SendSignals::class, 1);
    Queue::assertPushed(SendSignals::class, fn (SendSignals $job): bool => $job->queue === $queue
        && array_column(array_column($job->signals, 'payload'), 'name') === ['GameUpdated', 'Admin\TeamSaved']);
})->with([
    'a named queue' => ['hootery'],
    'the app default' => [null],
]);

it('gives every dispatch of the same event its own uuid', function () {
    inWebRequest(function (): void {
        event(new GameUpdated);
        event(new GameUpdated);
    });

    expect(sentEvents())->toHaveCount(2)
        ->and(array_unique(array_column(array_column(sentEvents(), 'payload'), 'uuid')))->toHaveCount(2);
});

it('sends nothing for what is not an object of a class in the events namespace', function (Closure $dispatch) {
    inWebRequest($dispatch);

    expect(sentRequest()['type'])->toBe('request')
        ->and(sentEvents())->toBeEmpty();
})->with([
    'a class outside the namespace' => [fn () => event(new EventOutsideTheNamespace)],
    'a name in the namespace without a payload' => [fn () => event('Workbench\App\Events\ScoreChanged')],
    'a name in the namespace with a payload that is no object' => [fn () => event('Workbench\App\Events\ScoreChanged', ['7:3'])],
    'a name in the namespace carrying an object from elsewhere' => [fn () => event('Workbench\App\Events\ScoreChanged', [new EventOutsideTheNamespace])],
]);

it('sends nothing for an event on the except list', function (array $except) {
    config(['hootery.events.except' => $except]);

    inWebRequest(function (): void {
        event(new GameUpdated);
        event(new TeamSaved);
    });

    expect(sentEventNames())->toBe(['GameUpdated']);
})->with([
    'by its name' => [['Admin\TeamSaved']],
    'by a pattern' => [['Admin\*']],
    'by its class' => [[TeamSaved::class]],
    'by its class with a leading backslash' => [['\\'.TeamSaved::class]],
    'by a pattern under the namespace' => [['Workbench\App\Events\Admin\*']],
]);

it('sends only the events on the only list once it names any', function (array $only) {
    config(['hootery.events.only' => $only]);

    inWebRequest(function (): void {
        event(new GameUpdated);
        event(new TeamSaved);
    });

    expect(sentEventNames())->toBe(['Admin\TeamSaved']);
})->with([
    'by its name' => [['Admin\TeamSaved']],
    'by a pattern' => [['Admin\*']],
    'by its class' => [[TeamSaved::class]],
    'by its class with a leading backslash' => [['\\'.TeamSaved::class]],
    'by a pattern under the namespace' => [['Workbench\App\Events\Admin\*']],
]);

it('lets the except list win over the only list', function () {
    config(['hootery.events.only' => ['*'], 'hootery.events.except' => ['GameUpdated']]);

    inWebRequest(function (): void {
        event(new GameUpdated);
        event(new TeamSaved);
    });

    expect(sentEventNames())->toBe(['Admin\TeamSaved']);
});

it('drops an anonymous event class, and logs it without the file it was declared in', function () {
    Log::spy();

    inWebRequest(fn () => event(new class extends GameUpdated {}));

    expect(sentEvents())->toBeEmpty();
    Log::shouldHaveReceived('warning')->once()->withArgs(fn (string $message, array $context): bool => $message === 'Hootery agent dropped an event with an invalid name'
        && $context === ['name' => 'GameUpdated@anonymous']);
});

it('drops an event whose name the server would refuse, and logs it', function (Closure $event) {
    Log::spy();
    $event = $event();

    inWebRequest(fn () => event($event));

    expect(sentEvents())->toBeEmpty();
    Log::shouldHaveReceived('warning')->once()->withArgs(fn (string $message, array $context): bool => $message === 'Hootery agent dropped an event with an invalid name'
        && $context === ['name' => class_basename($event)]);
})->with([
    'a letter outside ASCII' => [fn (): object => new Zápas],
    '129 characters' => [fn (): object => eventWithNameOf(129)],
]);

it('sends an event whose name is as long as the server takes', function () {
    inWebRequest(fn () => event(eventWithNameOf(128)));

    expect(sentEventNames())->toHaveCount(1)
        ->and(strlen(sentEventNames()[0]))->toBe(128);
});

it('logs dropped names at most once every ten minutes', function () {
    Log::spy();

    inWebRequest(function (): void {
        event(new Zápas);
        event(new class extends GameUpdated {});
    });

    Log::shouldHaveReceived('warning')->once();
});

it('checks a class the server would refuse once, however often it is dispatched', function () {
    RateLimiter::shouldReceive('attempt')->once();

    inWebRequest(function (): void {
        event(new Zápas);
        event(new Zápas);
        event(new Zápas);
    });

    expect(sentEvents())->toBeEmpty();
});

it('buffers an event only once the transaction it fired in commits', function () {
    $postsBeforeCommit = null;

    DB::transaction(function () use (&$postsBeforeCommit): void {
        foreach (range(1, HooteryAgent::MAX_BUFFERED_EVENTS) as $ignored) {
            event(new GameUpdated);
        }

        $postsBeforeCommit = Http::recorded()->count();
    });

    expect($postsBeforeCommit)->toBe(0)
        ->and(sentEvents())->toHaveCount(HooteryAgent::MAX_BUFFERED_EVENTS);
});

it('sends nothing for an event dispatched in a transaction that rolls back', function () {
    inWebRequest(function (): void {
        try {
            DB::transaction(function (): void {
                event(new GameUpdated);

                throw new RuntimeException('Saving the score failed');
            });
        } catch (RuntimeException) {
            //
        }
    });

    expect(sentRequest()['type'])->toBe('request')
        ->and(sentEvents())->toBeEmpty();
});

it('sends an event dispatched in a queued job after that job, with no trace id', function () {
    ScoreGame::dispatch();

    expect(ScoreGame::$postsWhenDone)->toBe(0)
        ->and(sentEvents())->toHaveCount(1)
        ->and(sentEvents()[0]['payload']['name'])->toBe('GameUpdated')
        ->and(sentEvents()[0])->toHaveKey('trace_id')
        ->and(sentEvents()[0]['trace_id'])->toBeNull();
});

it('hands nothing over again when its own job finishes', function () {
    $processed = [];
    Event::listen(JobProcessed::class, function (JobProcessed $event) use (&$processed): void {
        $processed[] = $event->job->resolveName();
    });

    ScoreGame::dispatch();

    expect($processed)->toBe([ScoreGame::class, SendSignals::class])
        ->and(ingestPosts())->toHaveCount(1);
});

it('sends the events of a queued job that failed after it', function () {
    expect(fn () => ScoreGameAndFail::dispatch())->toThrow(RuntimeException::class, 'Scoring failed');

    expect(sentEvents())->toHaveCount(1)
        ->and(sentEvents()[0]['trace_id'])->toBeNull();
});

it('sends the events of a job attempt that throws and is kept for a retry after that attempt', function () {
    useDatabaseQueue();
    ScoreGameAndRetry::dispatch();

    workNextJob();

    expect(waitingJobs())->toEqualCanonicalizing([ScoreGameAndRetry::class, SendSignals::class]);
});

it('captures nothing while its own job is pushed or processed, so an app listener on the queue cannot keep it sending forever', function (string $queueEvent) {
    useDatabaseQueue();
    Event::listen($queueEvent, function (): void {
        event(new GameUpdated);
    });
    DoNothing::dispatch();

    workNextJob();
    expect(waitingJobs())->toBe([SendSignals::class]);

    workNextJob();
    expect(waitingJobs())->toBe([])
        ->and(sentEvents())->toHaveCount(1);

    // The listener ran for the agent's own job as well: what it dispatched
    // then is not waiting to ride along with the next app job's event.
    DoNothing::dispatch();
    workNextJob();
    workNextJob();
    expect(waitingJobs())->toBe([])
        ->and(sentEvents())->toHaveCount(2);
})->with([
    'a listener on processed jobs' => [JobProcessed::class],
    'a listener on queued jobs' => [JobQueued::class],
]);

it('hands nothing over at the end of its own job, so what was captured around it waits for the next app job', function () {
    useDatabaseQueue();
    event(new GameUpdated);
    dispatch(new SendSignals([]));

    workNextJob();
    expect(waitingJobs())->toBe([]);

    DoNothing::dispatch();
    workNextJob();
    expect(waitingJobs())->toBe([SendSignals::class]);
});

it('hands the events of a request over even when recording the request itself fails, and logs that failure', function () {
    Log::spy();

    inWebRequest(function (): void {
        event(new GameUpdated);

        config(['hootery.ignore_paths' => [new stdClass]]);
    });

    expect(sentEvents())->toHaveCount(1);
    Log::shouldHaveReceived('error')->once()->withArgs(fn (string $message, array $context): bool => $message === 'Hootery agent could not record a request'
        && array_keys($context) === ['exception', 'error']
        && $context['exception'] === Error::class
        && filled($context['error']));
});

it('sends the events of an artisan command after it, with no trace id', function () {
    $postsWhenDone = null;
    Artisan::command('games:import', function () use (&$postsWhenDone): void {
        event(new GameUpdated);

        $postsWhenDone = Http::recorded()->count();
    });

    $this->artisan('games:import')->assertSuccessful();

    expect($postsWhenDone)->toBe(0)
        ->and(sentEvents())->toHaveCount(1)
        ->and(sentEvents()[0]['trace_id'])->toBeNull();
});

it('captures nothing while an ignored artisan command runs, and captures again once it is over', function (array $ignored) {
    config(['hootery.events.ignore_commands' => $ignored]);
    Artisan::command('games:import', function (): void {
        event(new GameUpdated);
    });
    Artisan::command('teams:sync', function (): void {
        event(new TeamSaved);
    });

    $this->artisan('games:import')->assertSuccessful();
    $this->artisan('teams:sync')->assertSuccessful();

    expect(sentEventNames())->toBe(['Admin\TeamSaved']);
})->with([
    'by its name' => [['games:import']],
    'by a pattern' => [['games:*']],
]);

it('keeps the events of an app job that runs inline in a web request until the response is out', function () {
    expect(config('queue.default'))->toBe('sync');
    $postsBeforeResponse = null;

    inWebRequest(function () use (&$postsBeforeResponse): void {
        ScoreGame::dispatch();

        $postsBeforeResponse = Http::recorded()->count();
    });

    expect($postsBeforeResponse)->toBe(0)
        ->and(eventPosts())->toHaveCount(1)
        ->and(sentEvents())->toHaveCount(1)
        ->and(sentEvents()[0]['trace_id'])->toBe(sentRequest()['trace_id']);
});

it('keeps the events of an artisan command called in a web request until the response is out', function () {
    $postsBeforeResponse = null;
    Artisan::command('games:import', function (): void {
        event(new GameUpdated);
    });

    inWebRequest(function () use (&$postsBeforeResponse): void {
        Artisan::call('games:import');

        $postsBeforeResponse = Http::recorded()->count();
    });

    expect($postsBeforeResponse)->toBe(0)
        ->and(sentEvents())->toHaveCount(1)
        ->and(sentEvents()[0]['trace_id'])->toBe(sentRequest()['trace_id']);
});

it('hands a full buffer to a job at once, wherever it fills, and drops nothing', function () {
    Artisan::command('games:idle', function (): void {
        //
    });

    foreach (range(1, HooteryAgent::MAX_BUFFERED_EVENTS + 1) as $ignored) {
        event(new GameUpdated);
    }

    expect(eventPosts())->toHaveCount(1)
        ->and(eventPosts()[0])->toHaveCount(HooteryAgent::MAX_BUFFERED_EVENTS);

    $this->artisan('games:idle')->assertSuccessful();

    expect(eventPosts())->toHaveCount(2)
        ->and(eventPosts()[1])->toHaveCount(1)
        ->and(array_unique(array_column(array_column(sentEvents(), 'payload'), 'uuid')))->toHaveCount(HooteryAgent::MAX_BUFFERED_EVENTS + 1);
});

it('returns nothing to the dispatcher, so the listeners after it still run', function () {
    $ranAfter = false;
    Event::listen('Workbench\App\Events\*', function () use (&$ranAfter): void {
        $ranAfter = true;
    });

    event(new GameUpdated);

    expect($ranAfter)->toBeTrue();
});

it('sends nothing for an event an app listener stops by returning false', function () {
    Event::listen(GameUpdated::class, fn (): bool => false);

    inWebRequest(fn () => event(new GameUpdated));

    expect(sentEvents())->toBeEmpty();
});

it('never throws into the app when the queue cannot take the job, and logs the lost events', function () {
    Log::spy();
    config(['queue.default' => 'missing']);

    inWebRequest(function (): void {
        event(new GameUpdated);
        event(new TeamSaved);
    });

    expect(sentEvents())->toBeEmpty();
    Log::shouldHaveReceived('error')->once()->withArgs(fn (string $message, array $context): bool => $message === 'Hootery agent could not queue events'
        && $context['events'] === 2
        && filled($context['error']));
});

it('never throws into the app when the queue fails to take a full buffer as the transaction commits, and logs the lost events', function () {
    // The database queue without its jobs table: the connection resolves,
    // and the push fails only once the transaction has committed.
    Log::spy();
    config(['queue.default' => 'database']);

    $saved = DB::transaction(function (): string {
        foreach (range(1, HooteryAgent::MAX_BUFFERED_EVENTS) as $ignored) {
            event(new GameUpdated);
        }

        return 'saved';
    });

    expect($saved)->toBe('saved');
    Log::shouldHaveReceived('error')->once()->withArgs(fn (string $message, array $context): bool => $message === 'Hootery agent could not queue events'
        && $context['events'] === HooteryAgent::MAX_BUFFERED_EVENTS);
});

it('never throws into the app when the queue connection itself defers pushes until commit', function () {
    // A connection set to after_commit would defer the push into another
    // connection's open transaction; the job opts out, so the failed push is
    // caught by the agent, not thrown by that commit.
    Log::spy();
    config([
        'queue.default' => 'database',
        'queue.connections.database.after_commit' => true,
        'database.connections.other' => config('database.connections.testing'),
    ]);

    DB::connection('other')->beginTransaction();
    DB::transaction(function (): void {
        foreach (range(1, HooteryAgent::MAX_BUFFERED_EVENTS) as $ignored) {
            event(new GameUpdated);
        }
    });
    Log::shouldHaveReceived('error')->once()->withArgs(fn (string $message): bool => $message === 'Hootery agent could not queue events');
    DB::connection('other')->commit();
});

it('never throws into the app when it fails while capturing, and logs the lost event', function () {
    Log::spy();
    app()->instance('db.transactions', new class
    {
        public function addCallback(): never
        {
            throw new RuntimeException('Transactions are broken');
        }
    });

    event(new GameUpdated);

    Log::shouldHaveReceived('error')->once()->withArgs(fn (string $message, array $context): bool => $message === 'Hootery agent could not capture an event'
        && $context === ['error' => 'Transactions are broken']);
});

it('never throws into the app when the lost event cannot be logged either', function () {
    Log::shouldReceive('error')->atLeast()->once()->andThrow(new RuntimeException('The log is down'));
    app()->instance('db.transactions', new class
    {
        public function addCallback(): never
        {
            throw new RuntimeException('Transactions are broken');
        }
    });

    event(new GameUpdated);
});

it('never throws into the app when the lost events of a full buffer cannot be logged either', function () {
    Log::shouldReceive('error')->atLeast()->once()->andThrow(new RuntimeException('The log is down'));
    config(['queue.default' => 'missing']);

    foreach (range(1, HooteryAgent::MAX_BUFFERED_EVENTS) as $ignored) {
        event(new GameUpdated);
    }
});
