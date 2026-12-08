<?php

declare(strict_types=1);

namespace Shared\Outbox;

use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Queue\Events\JobFailed;
use Illuminate\Queue\Events\JobProcessed;
use Illuminate\Support\ServiceProvider;

/**
 * Wires the outbox: its table, the relay command and its schedule. The relay runs every five
 * seconds; `withoutOverlapping(1)` skips a run while the previous one is still going, and its
 * lock expires after a minute (the default is a day), so a run killed mid-way stalls the relay
 * for a minute at most. SKIP LOCKED keeps relays on several servers from publishing a row twice.
 *
 * `outbox:redeliver` runs hourly without `withoutOverlapping()`: a run takes milliseconds, and a
 * second overlapping run finds nothing due (a reset row is unpublished and counted), so an overlap
 * only logs twice.
 *
 * The listener that marks a row handled is registered in every process; it does nothing for a
 * job without an outbox row id in its context.
 */
final class OutboxServiceProvider extends ServiceProvider
{
    public function boot(Dispatcher $events): void
    {
        $this->loadMigrationsFrom(__DIR__.'/Database/Migrations');
        $events->listen([JobProcessed::class, JobFailed::class], MarkOutboxMessageHandledListener::class);

        if (! $this->app->runningInConsole()) {
            return;
        }

        $this->commands([RelayOutboxCommand::class, RedeliverOutboxCommand::class]);

        $this->callAfterResolving(Schedule::class, static function (Schedule $schedule): void {
            $schedule->command('outbox:relay')->everyFiveSeconds()->withoutOverlapping(1);
            $schedule->command('outbox:redeliver')->hourly();
            $schedule->command('model:prune', ['--model' => [OutboxMessage::class]])->daily();
        });
    }
}
