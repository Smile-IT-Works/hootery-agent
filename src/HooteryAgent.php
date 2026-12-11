<?php

declare(strict_types=1);

namespace Siw\HooteryAgent;

use Carbon\CarbonInterface;
use Closure;
use Illuminate\Contracts\Bus\Dispatcher;
use Illuminate\Contracts\Queue\Job;
use Illuminate\Foundation\Http\Kernel as HttpKernel;
use Illuminate\Http\Client\Response as ClientResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Route;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Illuminate\View\ViewException;
use Siw\HooteryAgent\Jobs\SendSignals;
use Symfony\Component\ErrorHandler\Error\FatalError;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * Collects this app's signals during a request and sends them to the Hootery
 * server once the response has gone out. A failed send is dropped, never
 * retried and never reported, so the agent can neither slow the app down for
 * long nor break it, nor loop on its own errors. The events the app
 * dispatches are collected apart from that and travel through the app's
 * queue (SendSignals), which retries.
 */
class HooteryAgent
{
    public const int MAX_BUFFERED_SIGNALS = 100;

    /**
     * How many captured events wait for a hand-over before the full buffer
     * becomes a SendSignals job of its own.
     */
    public const int MAX_BUFFERED_EVENTS = 100;

    public const int MAX_TRACE_FRAMES = 50;

    public const int MAX_MESSAGE_CHARACTERS = 65_535;

    public const int MAX_PATH_CHARACTERS = 2_048;

    /**
     * Route parameter names whose values are secrets and never leave the app.
     */
    public const string SECRET_PARAMETER_PATTERN = '/token|signature|secret|hash|password|key/i';

    /**
     * The grouping path of every request no route matched, so made-up
     * addresses fold into one row instead of one per address.
     */
    public const string UNMATCHED_PATH = '(no route)';

    /**
     * A segment of a request no route matched that is safe to send: an
     * optional leading dot, then words of at most 20 lowercase letters
     * joined by "-", "_" or ".". Anything else may be a secret and is sent
     * as {*}; an allow-list, so a secret of an unforeseen shape is masked too.
     */
    public const string PLAIN_SEGMENT_PATTERN = '/^\.?[a-z]{1,20}(?:[-_.][a-z]{1,20})*$/';

    /**
     * An event name the server accepts: the event's class relative to the
     * events namespace, as ASCII class segments joined by backslashes, such
     * as GameUpdated or Admin\TeamSaved.
     */
    public const string EVENT_NAME_PATTERN = '/^[A-Za-z_][A-Za-z0-9_]*(\\\\[A-Za-z_][A-Za-z0-9_]*)*$/D';

    public const int MAX_EVENT_NAME_CHARACTERS = 128;

    /**
     * The events namespace of an app whose own namespace cannot be detected.
     */
    public const string FALLBACK_EVENT_NAMESPACE = 'App\Events';

    /**
     * How long one kind of log line stays quiet after it was written, so a
     * lasting problem cannot flood the app's log.
     */
    public const int LOG_QUIET_SECONDS = 600;

    /**
     * How every signal's time is sent: UTC with microseconds.
     */
    public const string TIMESTAMP_FORMAT = 'Y-m-d\TH:i:s.u\Z';

    /**
     * The signals recorded since the last send.
     *
     * @var list<array<string, mixed>>
     */
    private array $signals = [];

    /**
     * The events captured since the last hand-over to a SendSignals job,
     * apart from the signals above, so a flood of events cannot push a
     * request or an exception out.
     *
     * @var list<array<string, mixed>>
     */
    private array $events = [];

    /**
     * The id shared by everything recorded during one web request, which
     * links the request to the exceptions and events that happened in it.
     */
    private ?string $traceId = null;

    /**
     * The namespace whose classes are the app's events, once worked out.
     */
    private ?string $eventNamespace = null;

    /**
     * The kernel that handles this process's web requests, once there is
     * one. A queue worker or a console command never has it.
     */
    private ?HttpKernel $httpKernel = null;

    /**
     * The event classes in the namespace whose names the server would
     * refuse, kept for the life of the process so each is checked and
     * logged once, not on every dispatch.
     *
     * @var array<class-string, true>
     */
    private array $refusedEventClasses = [];

    /**
     * Whether the agent's own SendSignals job is being pushed or processed
     * right now. Nothing is captured meanwhile: an app listener on the
     * queue's own events that dispatches an app event would otherwise make
     * every send cause the next one.
     */
    private bool $sendingSignals = false;

    /**
     * The artisan commands running now, outermost first.
     *
     * @var list<string>
     */
    private array $runningCommands = [];

    /**
     * When the app finished handling the current request, before the
     * response is sent and the after-response work runs.
     */
    private ?CarbonInterface $handledAt = null;

    /**
     * Whether the agent may send anything: it is switched on and knows the
     * server and this environment's token.
     */
    public function isEnabled(): bool
    {
        return config()->boolean('hootery.enabled')
            && filled(config('hootery.url'))
            && filled(config('hootery.token'));
    }

    /**
     * The namespace whose classes are the app's events, without its outer
     * backslashes: the configured one, or Events under the app's own. Worked
     * out once. An app whose namespace cannot be detected gets App\Events,
     * with a log line. Never throws. Not part of the public API.
     *
     * @internal
     */
    public function eventNamespace(): string
    {
        if ($this->eventNamespace !== null) {
            return $this->eventNamespace;
        }

        $configured = config('hootery.events.namespace');

        if (is_string($configured) && trim($configured, '\\') !== '') {
            return $this->eventNamespace = trim($configured, '\\');
        }

        try {
            return $this->eventNamespace = app()->getNamespace().'Events';
        } catch (Throwable $exception) {
            $this->warnOnce('hootery-agent:namespace-not-detected', 'Hootery agent could not detect the app namespace', [
                'namespace' => self::FALLBACK_EVENT_NAMESPACE,
                'error' => $exception->getMessage(),
            ]);

            return $this->eventNamespace = self::FALLBACK_EVENT_NAMESPACE;
        }
    }

    /**
     * Capture an event the app dispatched, from the payload its dispatcher
     * hands every listener. Only an object of a class in the events
     * namespace counts, and of that object only its class name is ever
     * read. The uuid, the time and the trace id are taken now; the event
     * joins the buffer only once the open database transactions commit, so
     * an event of work that rolls back never counts.
     * Nothing is captured while the agent's own job is pushed or processed.
     * Never throws: a failure loses the event, with a log line, never the
     * app's own work. Not part of the public API.
     *
     * @internal
     *
     * @param  array<array-key, mixed>  $payload
     */
    public function appEventDispatched(array $payload): void
    {
        try {
            $event = $payload[0] ?? null;

            if ($this->sendingSignals || ! is_object($event)) {
                return;
            }

            $name = $this->eventName($event::class);

            if ($name === null || $this->isExcludedEvent($name) || $this->runsIgnoredCommand()) {
                return;
            }

            $signal = [
                'type' => 'event',
                'trace_id' => $this->inWebRequest() ? $this->traceId() : null,
                'occurred_at' => now()->utc()->format(self::TIMESTAMP_FORMAT),
                'payload' => [
                    'uuid' => (string) Str::uuid7(),
                    'name' => $name,
                ],
            ];

            $buffer = function () use ($signal): void {
                $this->bufferEvent($signal);
            };

            app()->bound('db.transactions') ? app('db.transactions')->addCallback($buffer) : $buffer();
        } catch (Throwable $exception) {
            $this->errorOnce('hootery-agent:event-not-captured', 'Hootery agent could not capture an event', [
                'error' => $exception->getMessage(),
            ]);
        }
    }

    /**
     * Note that an artisan command starts, so the events dispatched while
     * an ignored one runs can be told apart. Not part of the public API.
     *
     * @internal
     */
    public function commandStarting(string $command): void
    {
        $this->runningCommands[] = $command;
    }

    /**
     * Note that the artisan command started last is over, and hand over the
     * events captured during it. Not part of the public API.
     *
     * @internal
     */
    public function commandFinished(): void
    {
        array_pop($this->runningCommands);

        $this->workFinished();
    }

    /**
     * Note that a queued job is about to be processed: while it is the
     * agent's own, nothing is captured. Never throws. Not part of the
     * public API.
     *
     * @internal
     */
    public function jobProcessing(mixed $job): void
    {
        if ($this->isOwnJob($job)) {
            $this->sendingSignals = true;
        }
    }

    /**
     * Note that an attempt of a queued job is over, however it ended
     * (processed, failed, or thrown and kept for a retry), and hand over
     * the events captured during it. The end of the agent's own job hands
     * nothing over, so a send can never cause the next one; what was
     * captured around it waits for the next hand-over. Never throws. Not
     * part of the public API.
     *
     * @internal
     */
    public function jobAttempted(mixed $job): void
    {
        $this->sendingSignals = false;

        if (! $this->isOwnJob($job)) {
            $this->workFinished();
        }
    }

    /**
     * Hand over the events captured so far once a queued job or an artisan
     * command is over, as nothing else would outside a web request. Inside
     * one this does nothing: on the sync queue a job ends before the
     * response is out, so the hand-over waits for the request to end.
     */
    private function workFinished(): void
    {
        if (! $this->inWebRequest()) {
            $this->handEventsOver();
        }
    }

    /**
     * Whether the queue job is the agent's own SendSignals job.
     */
    private function isOwnJob(mixed $job): bool
    {
        try {
            return $job instanceof Job && $job->resolveName() === SendSignals::class;
        } catch (Throwable) {
            return false;
        }
    }

    /**
     * Record an exception the app reported, to be sent with the request it
     * happened in. Called by the exception handler, so exceptions the app
     * does not report are never seen. A process without web requests (a
     * queue worker, a console command) records nothing, as nothing would
     * send it; in a request the buffer keeps only the newest signals.
     */
    public function exceptionReported(Throwable $exception): void
    {
        try {
            if (! $this->isEnabled() || $this->runsWithoutRequests()) {
                return;
            }

            $this->signals[] = $this->exceptionSignal($exception);

            if (count($this->signals) > self::MAX_BUFFERED_SIGNALS) {
                array_shift($this->signals);
            }

            // A fatal error (memory, time limit) is reported at shutdown, and
            // the request it ends never finishes, so nothing else would send.
            if ($exception instanceof FatalError) {
                $this->send();
            }
        } catch (Throwable) {
            //
        }
    }

    /**
     * Take the kernel that handles this process's web requests, which tells
     * whether one is being handled. Not part of the public API.
     *
     * @internal
     */
    public function watchRequestsOf(HttpKernel $kernel): void
    {
        $this->httpKernel = $kernel;
    }

    /**
     * Mark the moment the app has its response, so the request's duration
     * leaves out sending it and the work that runs after it.
     */
    public function requestHandled(): void
    {
        $this->handledAt = now();
    }

    /**
     * Record the finished request, send it with the exceptions recorded
     * during it and hand over the events captured during it. Called by the
     * HTTP kernel after the response is sent. The events are handed over
     * and the trace id ends with the request, whether or not the request
     * itself could be recorded; a failure there is a log line, never a
     * reported exception, which the agent would capture as the app's own.
     */
    public function requestFinished(CarbonInterface $startedAt, Request $request, Response $response): void
    {
        $handledAt = $this->handledAt ?? now();
        $this->handledAt = null;

        try {
            if (! $this->isEnabled()) {
                return;
            }

            if (! $request->is(...(array) config('hootery.ignore_paths', []))) {
                $this->signals[] = $this->requestSignal($startedAt, $handledAt, $request, $response);
            }

            if ($this->signals !== []) {
                $this->send();
            }
        } catch (Throwable $exception) {
            $this->signals = [];

            $this->errorOnce('hootery-agent:request-not-recorded', 'Hootery agent could not record a request', [
                'exception' => $exception::class,
                'error' => $exception->getMessage(),
            ]);
        } finally {
            $this->handEventsOver();
            $this->traceId = null;
        }
    }

    /**
     * The request as an ingest signal. The path is the route pattern, so all
     * visits to one page group together; the real path goes beside it as
     * url_path, and the query string is never sent. A request no route
     * matched (the fallback route included) is grouped under one fixed path
     * instead. The real path of such a request, or of a route with a
     * parameter that takes slashes (a catch-all), is cleaned to plain
     * segments.
     *
     * @return array<string, mixed>
     */
    private function requestSignal(CarbonInterface $startedAt, CarbonInterface $handledAt, Request $request, Response $response): array
    {
        $route = $request->route();
        $matchedRoute = $route instanceof Route && ! $route->isFallback ? $route : null;
        $realPath = '/'.ltrim($request->path(), '/');
        $urlPath = $matchedRoute instanceof Route && ! $this->isCatchAll($matchedRoute)
            ? ['url_path' => $this->maskSecretParameters($realPath, $matchedRoute)]
            : $this->cleanUnmatchedPath($realPath);

        $signal = [
            'type' => 'request',
            'trace_id' => $this->traceId(),
            'occurred_at' => $startedAt->copy()->utc()->format(self::TIMESTAMP_FORMAT),
            'payload' => [
                'method' => $request->getMethod(),
                'path' => mb_substr($matchedRoute instanceof Route ? '/'.ltrim($matchedRoute->uri(), '/') : self::UNMATCHED_PATH, 0, self::MAX_PATH_CHARACTERS),
                'status_code' => $response->getStatusCode(),
                'duration_ms' => (int) round(abs($startedAt->diffInMilliseconds($handledAt))),
                ...$urlPath,
                'url_path' => mb_substr($urlPath['url_path'], 0, self::MAX_PATH_CHARACTERS),
                'route_name' => $matchedRoute?->getName(),
                'route_action' => $matchedRoute?->getActionName(),
                'peak_memory_bytes' => memory_get_peak_usage(true),
            ],
        ];

        // A long-lived worker (Octane, queue) keeps one peak for its lifetime;
        // resetting it makes the next request report its own.
        memory_reset_peak_usage();

        return $signal;
    }

    /**
     * The real path, or, when the route has a secret-looking parameter (a
     * password reset token, a signature), the path rebuilt from the route
     * pattern: each placeholder gets its parameter's value, except a secret
     * one, which keeps its {name}. An optional parameter left out of the URL
     * is left out here too.
     */
    private function maskSecretParameters(string $realPath, Route $route): string
    {
        if (preg_grep(self::SECRET_PARAMETER_PATTERN, $route->parameterNames()) === []) {
            return $realPath;
        }

        $parameters = $route->originalParameters();

        $path = preg_replace_callback('#(/?)\{(\w+)\??\}#', function (array $placeholder) use ($parameters): string {
            [, $slash, $name] = $placeholder;
            $value = $parameters[$name] ?? null;

            if (! is_scalar($value) || (string) $value === '') {
                return '';
            }

            return $slash.(preg_match(self::SECRET_PARAMETER_PATTERN, $name) === 1 ? '{'.$name.'}' : (string) $value);
        }, $route->uri());

        return '/'.ltrim((string) $path, '/');
    }

    /**
     * Whether a parameter of the route takes slashes (`->where('any', '.*')`),
     * so the route's pattern says nothing about the shape of its real paths.
     */
    private function isCatchAll(Route $route): bool
    {
        foreach ($route->wheres as $constraint) {
            if (is_string($constraint) && @preg_match('~^(?:'.$constraint.')$~', 'a/b') === 1) {
                return true;
            }
        }

        return false;
    }

    /**
     * The real path of a request no route matched, each segment that is not
     * plain words (PLAIN_SEGMENT_PATTERN) sent as {*}. With masking switched
     * off, the raw path instead, with the positions of the segments that
     * would be masked, counted from the first segment after the slash.
     *
     * @return array{url_path: string, masked_segments?: list<int>}
     */
    private function cleanUnmatchedPath(string $realPath): array
    {
        $segments = $realPath === '/' ? [] : explode('/', ltrim($realPath, '/'));
        $maskedSegments = array_keys(array_filter(
            $segments,
            fn (string $segment): bool => preg_match(self::PLAIN_SEGMENT_PATTERN, $segment) !== 1,
        ));

        if (! config()->boolean('hootery.mask', true)) {
            return ['url_path' => $realPath, 'masked_segments' => $maskedSegments];
        }

        foreach ($maskedSegments as $position) {
            $segments[$position] = '{*}';
        }

        return ['url_path' => '/'.implode('/', $segments)];
    }

    /**
     * Whether this process serves no web requests (a queue worker, a console
     * command), so nothing would ever send what it records.
     */
    private function runsWithoutRequests(): bool
    {
        return app()->runningInConsole() && ! app()->runningUnitTests();
    }

    /**
     * Whether a web request is being handled right now, from its start
     * until the work after its response is done: the HTTP kernel keeps the
     * request's start time for exactly that long.
     */
    private function inWebRequest(): bool
    {
        return $this->httpKernel?->requestStartedAt() !== null;
    }

    /**
     * The event's name: its class relative to the events namespace. Null
     * for a class outside that namespace, and for a name the server would
     * refuse (an anonymous class, a letter outside ASCII, too long), which
     * is dropped with a log line the first time the class is seen.
     *
     * @param  class-string  $class
     */
    private function eventName(string $class): ?string
    {
        $prefix = $this->eventNamespace().'\\';

        if (isset($this->refusedEventClasses[$class]) || ! str_starts_with($class, $prefix)) {
            return null;
        }

        $name = substr($class, strlen($prefix));

        if (strlen($name) > self::MAX_EVENT_NAME_CHARACTERS || preg_match(self::EVENT_NAME_PATTERN, $name) !== 1) {
            $this->refusedEventClasses[$class] = true;

            // An anonymous class carries the file it was declared in after a NUL byte.
            $this->warnOnce('hootery-agent:invalid-event-name', 'Hootery agent dropped an event with an invalid name', [
                'name' => Str::before($name, "\0"),
            ]);

            return null;
        }

        return $name;
    }

    /**
     * Whether the app's lists keep the event out: it is on the except list,
     * or the only list names events and this is none of them.
     */
    private function isExcludedEvent(string $name): bool
    {
        $only = $this->eventPatterns('only');

        return Str::is($this->eventPatterns('except'), $name)
            || ($only !== [] && ! Str::is($only, $name));
    }

    /**
     * One of the app's event lists as patterns relative to the events
     * namespace, so a full class name (GameUpdated::class, with or without
     * a leading backslash) matches the same event as its relative name.
     *
     * @return list<string>
     */
    private function eventPatterns(string $list): array
    {
        $prefix = $this->eventNamespace().'\\';

        return array_values(array_map(
            fn (mixed $pattern): string => Str::chopStart(ltrim((string) $pattern, '\\'), $prefix),
            (array) config('hootery.events.'.$list),
        ));
    }

    /**
     * Whether an artisan command the app keeps quiet is running.
     */
    private function runsIgnoredCommand(): bool
    {
        $ignored = (array) config('hootery.events.ignore_commands');

        foreach ($this->runningCommands as $command) {
            if (Str::is($ignored, $command)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Add a captured event to the buffer; a full buffer is handed over at
     * once, wherever that happens, so nothing is dropped. Runs as a
     * transaction commits, so it never throws.
     *
     * @param  array<string, mixed>  $signal
     */
    private function bufferEvent(array $signal): void
    {
        $this->events[] = $signal;

        if (count($this->events) >= self::MAX_BUFFERED_EVENTS) {
            $this->handEventsOver();
        }
    }

    /**
     * Hand the buffered events to one SendSignals job on the app's queue
     * and forget them. The buffer is emptied first, and nothing is captured
     * while the job is pushed (and, on the sync queue, run), so the push
     * itself never fills the buffer again.
     * Never throws: a queue that is down or misconfigured loses the events,
     * with a log line.
     */
    private function handEventsOver(): void
    {
        if ($this->events === []) {
            return;
        }

        $events = $this->events;
        $this->events = [];
        $this->sendingSignals = true;

        try {
            // The job opts out of a queue connection's own after_commit: the
            // events are already committed, and a push deferred into another
            // open transaction would fail there, out of reach of this catch.
            app(Dispatcher::class)->dispatch(
                (new SendSignals($events))->onQueue(config('hootery.queue'))->beforeCommit(),
            );
        } catch (Throwable $exception) {
            $this->errorOnce('hootery-agent:events-not-queued', 'Hootery agent could not queue events', [
                'events' => count($events),
                'error' => $exception->getMessage(),
            ]);
        } finally {
            $this->sendingSignals = false;
        }
    }

    /**
     * The trace id of the web request being recorded, started with its
     * first signal.
     */
    private function traceId(): string
    {
        return $this->traceId ??= (string) Str::uuid7();
    }

    /**
     * The exception as an ingest signal. A view exception is unwrapped to the
     * exception that caused it. The trace names places and calls only, never
     * argument values, and paths are relative to the app.
     *
     * @return array<string, mixed>
     */
    private function exceptionSignal(Throwable $exception): array
    {
        while ($exception instanceof ViewException && $exception->getPrevious() !== null) {
            $exception = $exception->getPrevious();
        }

        return [
            'type' => 'exception',
            'trace_id' => $this->traceId(),
            'occurred_at' => now()->utc()->format(self::TIMESTAMP_FORMAT),
            'payload' => [
                'exception_class' => Str::before($exception::class, "\0"),
                'message' => mb_substr($exception->getMessage(), 0, self::MAX_MESSAGE_CHARACTERS),
                'code' => (string) $exception->getCode(),
                'file' => $this->relativePath($exception->getFile()),
                'line' => $exception->getLine(),
                'trace' => $this->trace($exception),
                'php_version' => PHP_VERSION,
                'laravel_version' => app()->version(),
            ],
        ];
    }

    /**
     * The exception's stack, newest call first, as "file:line" and the call
     * made there, capped so the signal stays within the server's size limit.
     *
     * @return list<array{file: string, call: string}>
     */
    private function trace(Throwable $exception): array
    {
        return array_map(fn (array $frame): array => [
            'file' => isset($frame['file'])
                ? $this->relativePath($frame['file']).(isset($frame['line']) ? ':'.$frame['line'] : '')
                : '[internal]',
            // A closure ({closure:/full/path.php:12}) and an anonymous class
            // (class@anonymous\0/full/path.php:5) are named after their place.
            'call' => str_replace([$this->basePrefix(), "\0"], ['', ' '], ($frame['class'] ?? '').($frame['type'] ?? '').$frame['function']).'()',
        ], array_slice($exception->getTrace(), 0, self::MAX_TRACE_FRAMES));
    }

    /**
     * A path relative to the app's base path, so traces do not carry the
     * server's directory layout.
     */
    private function relativePath(string $path): string
    {
        return Str::after($path, $this->basePrefix());
    }

    /**
     * The app's base path with its trailing slash, as it starts every path.
     */
    private function basePrefix(): string
    {
        return rtrim(base_path(), '/').'/';
    }

    /**
     * Post the recorded signals to the server and forget them, whatever the
     * outcome. A failed post is never retried here, so it is logged as an
     * error: a wrong token or an unreachable server shows up in the app's
     * log instead of as a quiet dashboard.
     */
    private function send(): void
    {
        $signals = $this->signals;
        $this->signals = [];
        $this->traceId = null;

        try {
            $response = $this->postSignals(
                $signals,
                config()->float('hootery.connect_timeout'),
                config()->float('hootery.timeout'),
            );
        } catch (Throwable $exception) {
            $this->logFailedDelivery(null, $exception->getMessage());

            return;
        }

        $this->checkIngestAnswer($response);
    }

    /**
     * Post signals to the server's ingest door with this environment's
     * token. Shared by the request path and SendSignals; not part of the
     * public API.
     *
     * @internal
     *
     * @param  list<array<string, mixed>>  $signals
     */
    public function postSignals(array $signals, float $connectTimeout, float $timeout): ClientResponse
    {
        // Never redirected: a redirect would carry the token elsewhere.
        return Http::acceptJson()
            ->withoutRedirecting()
            ->withToken((string) config('hootery.token'))
            ->connectTimeout($connectTimeout)
            ->timeout($timeout)
            ->post($this->ingestUrl(), ['signals' => $signals]);
    }

    /**
     * Log a reply that is not the ingest answer, or one that rejected some
     * of the signals, as an error: those signals are lost. Never throws.
     * Not part of the public API.
     *
     * @internal
     */
    public function checkIngestAnswer(ClientResponse $response): void
    {
        // Only the ingest answer counts: a wrong host can answer 200 too.
        if ($response->status() !== 202 || ! is_int($response->json('accepted'))) {
            $this->logFailedDelivery($response->status(), $response->reason());

            return;
        }

        if ((int) $response->json('rejected', 0) > 0) {
            $this->errorOnce('hootery-agent:signals-rejected', 'Hootery server rejected signals', [
                'url' => $this->ingestUrl(),
                'rejected' => (int) $response->json('rejected'),
                'errors' => $response->json('errors', []),
            ]);
        }
    }

    /**
     * Log a post that did not arrive and will not be tried again as an
     * error, so a wrong token or an unreachable server shows up in the
     * app's log. Never throws. Not part of the public API.
     *
     * @internal
     */
    public function logFailedDelivery(?int $status, string $error): void
    {
        $this->errorOnce('hootery-agent:delivery-failed', 'Hootery agent could not deliver signals', [
            'url' => $this->ingestUrl(),
            'status' => $status,
            'error' => $error,
        ]);
    }

    /**
     * Log an attempt to post that did not arrive and will be tried again,
     * as a warning. Never throws. Not part of the public API.
     *
     * @internal
     */
    public function logRetriedDelivery(?int $status, string $error, int $attempt): void
    {
        $this->warnOnce('hootery-agent:delivery-retried', 'Hootery agent will retry delivering signals', [
            'url' => $this->ingestUrl(),
            'status' => $status,
            'error' => $error,
            'attempt' => $attempt,
        ]);
    }

    /**
     * Log that the app's events are not listened for because setting the
     * listeners up failed as the app booted, as a warning: the app carries
     * on without them. Never throws. Not part of the public API.
     *
     * @internal
     */
    public function logEventCaptureNotStarted(string $error): void
    {
        $this->warnOnce('hootery-agent:event-capture-not-started', 'Hootery agent could not start capturing events', [
            'error' => $error,
        ]);
    }

    /**
     * The server's ingest door.
     */
    private function ingestUrl(): string
    {
        return rtrim((string) config('hootery.url'), '/').'/api/ingest';
    }

    /**
     * Log a warning (odd, but handled) at most once every ten minutes per
     * kind. Never throws.
     *
     * @param  array<string, mixed>  $context
     */
    private function warnOnce(string $key, string $message, array $context): void
    {
        $this->logOnce($key, fn () => Log::warning($message, $context));
    }

    /**
     * Log an error (something was lost) at most once every ten minutes per
     * kind. Never throws.
     *
     * @param  array<string, mixed>  $context
     */
    private function errorOnce(string $key, string $message, array $context): void
    {
        $this->logOnce($key, fn () => Log::error($message, $context));
    }

    /**
     * Write a log line at most once per kind in LOG_QUIET_SECONDS, so a
     * lasting problem cannot flood the app's log. A plain log line, never a
     * reported exception, so the agent cannot capture its own failure.
     * Never throws: when the cache that counts the lines is down the line
     * is written anyway, and when the log is down as well it is lost.
     */
    private function logOnce(string $key, Closure $log): void
    {
        try {
            try {
                RateLimiter::attempt($key, maxAttempts: 1, callback: $log, decaySeconds: self::LOG_QUIET_SECONDS);
            } catch (Throwable) {
                $log();
            }
        } catch (Throwable) {
            //
        }
    }
}
