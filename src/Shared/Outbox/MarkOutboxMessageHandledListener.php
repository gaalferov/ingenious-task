<?php

declare(strict_types=1);

namespace Shared\Outbox;

use Illuminate\Database\ConnectionInterface;
use Illuminate\Queue\Events\JobFailed;
use Illuminate\Queue\Events\JobProcessed;
use Illuminate\Support\Facades\Context;
use Throwable;

/**
 * Marks an outbox row handled when the worker is done with its job: the job succeeded, or it
 * failed for good and sits in `failed_jobs`. The relay put the row id into the hidden context,
 * and Laravel restores that context before the job runs. A job that released itself (a rate
 * limit) runs again later, so it is not done yet. A job dispatched from inside an outbox job
 * inherits the context; its class differs from the row's, so it does not mark the row.
 *
 * It never throws: on `JobFailed` it runs before the worker's own listener that records the job
 * in `failed_jobs`, so an exception here would keep a failed job out of `failed_jobs` and out of
 * reach of `queue:retry`. The update runs in its own savepoint, because on PostgreSQL a failed
 * statement aborts the surrounding transaction (the relay's, when the sync queue runs the job
 * inside it). A row left unmarked is published once more by `outbox:redeliver`.
 */
final readonly class MarkOutboxMessageHandledListener
{
    public function __construct(
        private ConnectionInterface $db,
    ) {}

    public function handle(JobProcessed|JobFailed $event): void
    {
        if ($event instanceof JobProcessed && $event->job->isReleased()) {
            return;
        }

        $id = Context::getHidden(OutboxMessage::CONTEXT_KEY);

        if (! is_int($id)) {
            return;
        }

        try {
            $this->db->transaction(static fn (): int => OutboxMessage::query()
                ->whereKey($id)
                ->where('job', $event->job->resolveQueuedJobClass())
                ->whereNull('handled_at')
                ->update(['handled_at' => now()]));
        } catch (Throwable $e) {
            report($e);
        }
    }
}
