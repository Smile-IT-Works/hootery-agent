<?php

declare(strict_types=1);

namespace Siw\HooteryAgent;

use Illuminate\Console\Events\CommandFinished;
use Illuminate\Console\Events\CommandStarting;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Contracts\Http\Kernel as HttpKernelContract;
use Illuminate\Foundation\Exceptions\Handler;
use Illuminate\Foundation\Http\Events\RequestHandled;
use Illuminate\Foundation\Http\Kernel as HttpKernel;
use Illuminate\Queue\Events\JobAttempted;
use Illuminate\Queue\Events\JobProcessing;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\ServiceProvider;
use Siw\HooteryAgent\Console\Commands\TestConnectionCommand;
use Throwable;

class HooteryAgentServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__.'/../config/hootery.php', 'hootery');

        $this->app->singleton(HooteryAgent::class);
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        // Hooked on the contract, so an app that binds its own kernel class
        // is captured too.
        $this->callAfterResolving(HttpKernelContract::class, function (HttpKernelContract $kernel): void {
            if ($kernel instanceof HttpKernel) {
                $agent = $this->app->make(HooteryAgent::class);

                $agent->watchRequestsOf($kernel);
                $kernel->whenRequestLifecycleIsLongerThan(-1, $agent->requestFinished(...));
            }
        });

        Event::listen(RequestHandled::class, fn () => $this->app->make(HooteryAgent::class)->requestHandled());

        // The callback returns nothing: returning false would stop the app's
        // own logging of the exception.
        $this->callAfterResolving(ExceptionHandler::class, function (ExceptionHandler $handler): void {
            if ($handler instanceof Handler) {
                $handler->reportable(function (Throwable $exception): void {
                    $this->app->make(HooteryAgent::class)->exceptionReported($exception);
                });
            }
        });

        $this->captureAppEvents();

        if (! $this->app->runningInConsole()) {
            return;
        }

        $this->publishes([
            __DIR__.'/../config/hootery.php' => config_path('hootery.php'),
        ], ['hootery-agent', 'hootery-agent-config']);

        $this->commands([
            TestConnectionCommand::class,
        ]);
    }

    /**
     * Listen for the app's own events, and for the ends of job attempts and
     * artisan commands, where the captured events are handed over outside a
     * web request. Only while the agent is enabled, so an app without it
     * set up pays for no listener. The one wildcard covers the events
     * namespace alone, never every framework event. Each listener returns
     * nothing: returning false would stop the app's own listeners. A
     * failure here (a broken setting) leaves the app booting without the
     * listeners, with a log line.
     */
    private function captureAppEvents(): void
    {
        $agent = $this->app->make(HooteryAgent::class);

        try {
            if (! $agent->isEnabled()) {
                return;
            }

            Event::listen($agent->eventNamespace().'\\*', function (string $event, array $payload) use ($agent): void {
                $agent->appEventDispatched($payload);
            });

            Event::listen(JobProcessing::class, function (JobProcessing $event) use ($agent): void {
                $agent->jobProcessing($event->job);
            });

            // After every attempt, however it ended: a thrown attempt that
            // is kept for a retry fires neither JobProcessed nor JobFailed.
            Event::listen(JobAttempted::class, function (JobAttempted $event) use ($agent): void {
                $agent->jobAttempted($event->job);
            });

            Event::listen(CommandStarting::class, function (CommandStarting $event) use ($agent): void {
                $agent->commandStarting($event->command);
            });

            Event::listen(CommandFinished::class, function () use ($agent): void {
                $agent->commandFinished();
            });
        } catch (Throwable $exception) {
            $agent->logEventCaptureNotStarted($exception->getMessage());
        }
    }
}
