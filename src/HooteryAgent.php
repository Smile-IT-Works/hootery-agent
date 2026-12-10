<?php

declare(strict_types=1);

namespace Siw\HooteryAgent;

use Carbon\CarbonInterface;
use Illuminate\Contracts\Bus\Dispatcher;
use Illuminate\Http\Client\Response as ClientResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Route;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Illuminate\View\ViewException;
use Siw\HooteryAgent\Jobs\SendEvent;
use Symfony\Component\ErrorHandler\Error\FatalError;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * Collects this app's signals during a request and sends them to the Hootery
 * server once the response has gone out. A failed send is dropped, never
 * retried and never reported, so the agent can neither slow the app down for
 * long nor break it, nor loop on its own errors. Events the app publishes
 * travel apart from that, through the app's queue (SendEvent).
 */
class HooteryAgent
{
    public const int MAX_BUFFERED_SIGNALS = 100;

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
     * An event name the server accepts: lowercase words and digits joined
     * by single dots, dashes or underscores, such as user.registered.
     */
    public const string EVENT_NAME_PATTERN = '/^[a-z0-9]+([._-][a-z0-9]+)*$/D';

    public const int MAX_EVENT_NAME_CHARACTERS = 64;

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
     * The id shared by every signal recorded until the next send, which links
     * a request to the exceptions that happened in it.
     */
    private ?string $traceId = null;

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
     * Publish a business fact that just happened in the app, such as
     * user.registered. Its uuid and time are taken now; the job that sends
     * it is pushed only once the open database transactions commit, so a
     * rolled-back fact never counts, and never at all while the agent is
     * not enabled. A name the server would refuse, or one that is not a
     * string at all, is dropped with a log line.
     * Never throws: a full queue or a missing connection loses the event,
     * with a log line, never the app's own work.
     */
    public function event(mixed $name): void
    {
        try {
            if (! $this->isEnabled()) {
                return;
            }

            if (! is_string($name) || strlen($name) > self::MAX_EVENT_NAME_CHARACTERS || preg_match(self::EVENT_NAME_PATTERN, $name) !== 1) {
                $this->warnOnce('hootery-agent:invalid-event-name', 'Hootery agent dropped an event with an invalid name', [
                    'name' => is_string($name) ? $name : get_debug_type($name),
                ]);

                return;
            }

            $job = (new SendEvent((string) Str::uuid7(), $name, now()->utc()->format(self::TIMESTAMP_FORMAT)))
                ->onQueue(config('hootery.queue'))
                ->beforeCommit();

            // Deferred here, and only here: the job opts out of a queue
            // connection's own after_commit, so a push that fails at commit
            // time is caught below instead of thrown out of a transaction.
            $push = function () use ($job): void {
                try {
                    app(Dispatcher::class)->dispatch($job);
                } catch (Throwable $exception) {
                    $this->warnAboutEventNotQueued($exception);
                }
            };

            app()->bound('db.transactions') ? app('db.transactions')->addCallback($push) : $push();
        } catch (Throwable $exception) {
            $this->warnAboutEventNotQueued($exception);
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
     * Mark the moment the app has its response, so the request's duration
     * leaves out sending it and the work that runs after it.
     */
    public function requestHandled(): void
    {
        $this->handledAt = now();
    }

    /**
     * Record the finished request and send it with everything recorded during
     * it. Called by the HTTP kernel after the response is sent.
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
        } catch (Throwable) {
            $this->signals = [];
            $this->traceId = null;
        }
    }

    /**
     * The request as an ingest signal. The path is the route pattern, so all
     * visits to one page group together; the real path goes in the payload,
     * and the query string is never sent. A request no route matched (the
     * fallback route included) is grouped under one fixed path instead. The
     * real path of such a request, or of a route with a parameter that takes
     * slashes (a catch-all), is cleaned to plain segments.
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
            'method' => $request->getMethod(),
            'path' => mb_substr($matchedRoute instanceof Route ? '/'.ltrim($matchedRoute->uri(), '/') : self::UNMATCHED_PATH, 0, self::MAX_PATH_CHARACTERS),
            'status_code' => $response->getStatusCode(),
            'duration_ms' => (int) round(abs($startedAt->diffInMilliseconds($handledAt))),
            'payload' => [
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
     * The trace id of the signals being recorded, started with the first one.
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
            'exception_class' => Str::before($exception::class, "\0"),
            'message' => mb_substr($exception->getMessage(), 0, self::MAX_MESSAGE_CHARACTERS),
            'payload' => [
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
     * outcome. A failed post is logged, so a wrong token or an unreachable
     * server shows up in the app's log instead of as a quiet dashboard.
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
            $this->warnAboutFailedDelivery(null, $exception->getMessage());

            return;
        }

        $this->checkIngestAnswer($response);
    }

    /**
     * Post signals to the server's ingest door with this environment's
     * token. Shared by the request path and SendEvent; not part of the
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
     * of the signals. Not part of the public API.
     *
     * @internal
     */
    public function checkIngestAnswer(ClientResponse $response): void
    {
        // Only the ingest answer counts: a wrong host can answer 200 too.
        if ($response->status() !== 202 || ! is_int($response->json('accepted'))) {
            $this->warnAboutFailedDelivery($response->status(), $response->reason());

            return;
        }

        if ((int) $response->json('rejected', 0) > 0) {
            $this->warnOnce('hootery-agent:signals-rejected', 'Hootery server rejected signals', [
                'url' => $this->ingestUrl(),
                'rejected' => (int) $response->json('rejected'),
                'errors' => $response->json('errors', []),
            ]);
        }
    }

    /**
     * Log a post that did not arrive, so a wrong token or an unreachable
     * server shows up in the app's log. Not part of the public API.
     *
     * @internal
     */
    public function warnAboutFailedDelivery(?int $status, string $error): void
    {
        $this->warnOnce('hootery-agent:delivery-failed', 'Hootery agent could not deliver signals', [
            'url' => $this->ingestUrl(),
            'status' => $status,
            'error' => $error,
        ]);
    }

    /**
     * Log an event that never reached the queue, so a queue that is down or
     * misconfigured shows up in the app's log instead of as events that
     * never arrive. Never throws, as event() promises: when the log is down
     * as well, the event is lost without a trace.
     */
    private function warnAboutEventNotQueued(Throwable $exception): void
    {
        try {
            $this->warnOnce('hootery-agent:event-not-queued', 'Hootery agent could not queue an event', [
                'error' => $exception->getMessage(),
            ]);
        } catch (Throwable) {
            //
        }
    }

    /**
     * The server's ingest door.
     */
    private function ingestUrl(): string
    {
        return rtrim((string) config('hootery.url'), '/').'/api/ingest';
    }

    /**
     * Log a warning at most once every ten minutes per kind, so a lasting
     * problem cannot flood the app's log. A plain log line, never a reported
     * exception, so the agent cannot capture its own failure.
     *
     * @param  array<string, mixed>  $context
     */
    private function warnOnce(string $key, string $message, array $context): void
    {
        $warn = fn () => Log::warning($message, $context);

        try {
            RateLimiter::attempt($key, maxAttempts: 1, callback: $warn, decaySeconds: 600);
        } catch (Throwable) {
            // The cache that counts the warnings is down too: warn anyway.
            $warn();
        }
    }
}
