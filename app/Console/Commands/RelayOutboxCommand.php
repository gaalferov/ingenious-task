<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\OutboxMessage;
use Illuminate\Console\Command;
use Illuminate\Contracts\Bus\Dispatcher;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Database\ConnectionInterface;
use Throwable;
use UnexpectedValueException;

/**
 * Publishes outbox messages to the queue, oldest first, each in its own transaction: the row
 * is locked (SKIP LOCKED, so parallel relays take different rows), its job is dispatched, and
 * the row is marked published. A crash between the dispatch and the commit publishes the job
 * again on the next run: at least once, never lost. A failure stops the run and is reported;
 * the next run starts from the same row.
 *
 * Scheduled every second without `withoutOverlapping()`: a run killed mid-way would keep the
 * scheduler's lock for 24 hours, and SKIP LOCKED already makes parallel runs safe.
 */
final class RelayOutboxCommand extends Command
{
    protected $signature = 'outbox:relay {--limit=100 : The most messages to publish in this run}';

    protected $description = 'Publish recorded outbox messages to the queue';

    public function handle(ConnectionInterface $db, Dispatcher $dispatcher): int
    {
        $limit = (int) $this->option('limit');
        $published = 0;

        try {
            for (; $published < $limit; $published++) {
                if (! $db->transaction(fn (): bool => $this->publishNext($dispatcher))) {
                    break;
                }
            }
        } catch (Throwable $e) {
            report($e);
            $this->error("Publishing stopped after {$published} outbox message(s): {$e->getMessage()}");

            return self::FAILURE;
        }

        $this->info("Published {$published} outbox message(s).");

        return self::SUCCESS;
    }

    /** False when nothing is left to publish. */
    private function publishNext(Dispatcher $dispatcher): bool
    {
        $message = OutboxMessage::query()
            ->whereNull('published_at')
            ->orderBy('id')
            ->lock('for update skip locked')
            ->first();

        if ($message === null) {
            return false;
        }

        $dispatcher->dispatch($this->job($message));
        $message->update(['published_at' => now()]);

        return true;
    }

    private function job(OutboxMessage $message): ShouldQueue
    {
        $job = unserialize($message->payload, ['allowed_classes' => [$message->job]]);

        if (! $job instanceof ShouldQueue) {
            throw new UnexpectedValueException("Outbox message {$message->id} does not hold a queued job of class {$message->job}.");
        }

        return $job;
    }
}
