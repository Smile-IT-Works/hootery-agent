<?php

declare(strict_types=1);

namespace Siw\HooteryAgent\Jobs;

use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\Jobs\SyncJob;
use Siw\HooteryAgent\HooteryAgent;
use Throwable;

/**
 * Posts one event the app published to the server, off the request. A send
 * that may pass later (unreachable server, timeout, 429, 5xx) is released
 * back to the queue with a growing delay; any other answer ends the job, as
 * a retry would get the same one. The job never throws: a thrown exception
 * would be reported by the worker on every attempt, and on the sync queue it
 * would reach the code that published the event. After the last attempt
 * the event is dropped with a log line, never a failed job.
 */
class SendEvent implements ShouldQueue
{
    use Queueable;

    public int $tries = 5;

    /**
     * Seconds to wait before each retry, one per attempt that may follow.
     *
     * @var list<int>
     */
    public array $backoff = [10, 60, 300, 900];

    public function __construct(
        public readonly string $uuid,
        public readonly string $name,
        public readonly string $occurredAt,
    ) {}

    public function handle(HooteryAgent $agent): void
    {
        if (! $agent->isEnabled()) {
            return;
        }

        $timeout = config()->float('hootery.event_timeout');

        try {
            $response = $agent->postSignals([[
                'type' => 'event',
                'uuid' => $this->uuid,
                'name' => $this->name,
                'occurred_at' => $this->occurredAt,
            ]], $timeout, $timeout);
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
     * Release the job for another attempt, or, after the last one, log the
     * lost event and let the job end. Without a queue job (the handler called
     * directly) and on the sync queue, which runs a job once and ignores a
     * release, nothing could run it again, so the first attempt is the last.
     */
    private function retryOrDrop(HooteryAgent $agent, ?int $status, string $error): void
    {
        if ($this->job !== null && ! $this->job instanceof SyncJob && $this->attempts() < $this->tries) {
            $this->release($this->backoff[min($this->attempts(), count($this->backoff)) - 1]);

            return;
        }

        $agent->warnAboutFailedDelivery($status, $error);
    }
}
