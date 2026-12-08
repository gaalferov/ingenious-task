<?php

declare(strict_types=1);

namespace Shared\Outbox;

use Illuminate\Console\Command;
use Illuminate\Contracts\Bus\Dispatcher;
use Illuminate\Contracts\Encryption\Encrypter;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Facades\Context;
use Throwable;
use UnexpectedValueException;

/**
 * Publishes outbox messages to the queue, oldest first, each in its own transaction: the row
 * is locked (SKIP LOCKED, so parallel relays take different rows), its job is decrypted and
 * dispatched, and the row is marked published. A crash between the dispatch and the commit
 * publishes the job again on the next run: at least once, never lost. A failure (the queue is
 * down, a payload that does not decrypt) stops the run and is reported; the next run starts
 * from the same row.
 *
 * The job is dispatched with the row id in Laravel's hidden context, which travels in the queue
 * payload, so `MarkOutboxMessageHandledListener` can mark the row when the worker is done with
 * the job.
 */
final class RelayOutboxCommand extends Command
{
    protected $signature = 'outbox:relay {--limit=100 : The most messages to publish in this run}';

    protected $description = 'Publish recorded outbox messages to the queue';

    public function handle(ConnectionInterface $db, Dispatcher $dispatcher, Encrypter $encrypter): int
    {
        $limit = filter_var($this->option('limit'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);

        if ($limit === false) {
            $this->error('The --limit option must be a positive integer.');

            return self::INVALID;
        }

        $published = 0;

        try {
            for (; $published < $limit; $published++) {
                if (! $db->transaction(fn (): bool => $this->publishNext($dispatcher, $encrypter))) {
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
    private function publishNext(Dispatcher $dispatcher, Encrypter $encrypter): bool
    {
        $message = OutboxMessage::query()
            ->whereNull('published_at')
            ->orderBy('id')
            ->lock('for update skip locked')
            ->first();

        if ($message === null) {
            return false;
        }

        $job = $this->job($message, $encrypter);
        Context::scope(
            static fn (): mixed => $dispatcher->dispatch($job),
            hidden: [OutboxMessage::CONTEXT_KEY => $message->id],
        );
        $message->update(['published_at' => now()]);

        return true;
    }

    private function job(OutboxMessage $message, Encrypter $encrypter): ShouldQueue
    {
        $job = unserialize($encrypter->decryptString($message->payload), ['allowed_classes' => [$message->job]]);

        if (! $job instanceof ShouldQueue) {
            throw new UnexpectedValueException("Outbox message {$message->id} does not hold a queued job of class {$message->job}.");
        }

        return $job;
    }
}
