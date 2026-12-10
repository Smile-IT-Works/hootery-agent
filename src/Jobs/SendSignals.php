<?php

declare(strict_types=1);

namespace Siw\HooteryAgent\Jobs;

use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\Jobs\SyncJob;
use Siw\HooteryAgent\HooteryAgent;
use Throwable;

/**
 * Posts a list of signals to the server in one request, off the request
 * they were captured in: the events the agent hands over. A send that may
 * pass later (unreachable server, timeout, 429, 5xx) is released back to
 * the queue with a growing delay; any other answer ends the job, as a retry
 * would get the same one. The server counts an event's uuid once, so a
 * retry never doubles it. The job never throws, a broken setting or a log
 * that is down included: a thrown exception would be reported by the
 * worker on every attempt, and on the sync queue it would reach the code
 * the events were captured in. A retried attempt is a warning in the log;
 * after the last attempt the signals are dropped with an error there, never
 * a failed job.
 */
class SendSignals implements ShouldQueue
{
    use Queueable;

    public int $tries = 5;

    /**
     * Seconds to wait before each retry, one per attempt that may follow.
     *
     * @var list<int>
     */
    public array $backoff = [10, 60, 300, 900];

    /**
     * @param  list<array<string, mixed>>  $signals
     */
    public function __construct(public readonly array $signals) {}

    public function handle(HooteryAgent $agent): void
    {
        try {
            if (! $agent->isEnabled()) {
                return;
            }

            $timeout = config()->float('hootery.event_timeout');
            $response = $agent->postSignals($this->signals, $timeout, $timeout);
        } catch (Throwable $exception) {
            $this->retryOrDrop($agent, null, $exception->getMessage());

            return;
        }

        if ($response->status() === 429 || $response->serverError()) {
            $this->retryOrDrop($agent, $response->status(), $response->reason());

            return;
        }

        $agent->checkIngestAnswer($response);
    }

    /**
     * Release the job for another attempt, with a warning in the log, or,
     * after the last one, log the lost signals as an error and let the job
     * end. Without a queue job (the handler called directly) and on the
     * sync queue, which runs a job once and ignores a release, nothing
     * could run it again, so the first attempt is the last.
     */
    private function retryOrDrop(HooteryAgent $agent, ?int $status, string $error): void
    {
        if ($this->job !== null && ! $this->job instanceof SyncJob && $this->attempts() < $this->tries) {
            $agent->logRetriedDelivery($status, $error, $this->attempts());
            $this->release($this->backoff[min($this->attempts(), count($this->backoff)) - 1]);

            return;
        }

        $agent->logFailedDelivery($status, $error);
    }
}
