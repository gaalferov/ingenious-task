<?php

declare(strict_types=1);

namespace Shared\Outbox;

use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Publishes again, once, a job that was published long ago and never handled: the queue lost it
 * (Redis lost its last writes, a failover, an eviction, a flush). The row's `published_at` is
 * reset and the relay publishes it on its next run. A job still not handled after that one
 * redelivery means something else is broken (no worker reads its queue, the mark keeps failing):
 * it is logged as an error on every run until it is handled or pruned, and is not sent again.
 *
 * `--after` must exceed the longest retry window of any outbox job, or a job that is still
 * retrying gets a second copy (`NotifyCustomer`: 8 tries over about 11.4 hours).
 */
final class RedeliverOutboxCommand extends Command
{
    protected $signature = 'outbox:redeliver {--after=24 : Hours after publishing}';

    protected $description = 'Publish again, once, outbox messages the worker never handled';

    public function handle(): int
    {
        $after = filter_var($this->option('after'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);

        if ($after === false) {
            $this->error('The --after option must be a positive integer.');

            return self::INVALID;
        }

        $cutOff = now()->subHours($after);
        $due = $this->unhandled($cutOff)->where('redeliveries', '<', OutboxMessage::MAX_REDELIVERIES)->get();

        foreach ($due as $message) {
            Log::warning('Outbox message redelivered: the worker never handled it.', [
                'id' => $message->id,
                'job' => $message->job,
                'published_at' => $message->published_at?->toIso8601String(),
            ]);
        }

        $redelivered = $this->unhandled($cutOff)
            ->where('redeliveries', '<', OutboxMessage::MAX_REDELIVERIES)
            ->whereKey($due->modelKeys())
            ->update(['published_at' => null, 'redeliveries' => DB::raw('redeliveries + 1')]);

        $stuck = $this->unhandled($cutOff)->where('redeliveries', '>=', OutboxMessage::MAX_REDELIVERIES)->pluck('id')->all();

        if ($stuck !== []) {
            Log::error('Outbox messages not handled after a redelivery.', ['ids' => $stuck]);
        }

        $this->info("Redelivering {$redelivered} outbox message(s).");
        $this->info(count($stuck).' outbox message(s) not handled after a redelivery.');

        return self::SUCCESS;
    }

    /** @return Builder<OutboxMessage> */
    private function unhandled(Carbon $cutOff): Builder
    {
        return OutboxMessage::query()
            ->where('published_at', '<=', $cutOff)
            ->whereNull('handled_at')
            ->orderBy('id');
    }
}
