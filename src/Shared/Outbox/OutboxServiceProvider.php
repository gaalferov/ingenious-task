<?php

declare(strict_types=1);

namespace Shared\Outbox;

use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\ServiceProvider;

/**
 * Wires the outbox: its table, the relay command and its schedule. The relay runs every five
 * seconds; `withoutOverlapping(1)` skips a run while the previous one is still going, and its
 * lock expires after a minute (the default is a day), so a run killed mid-way stalls the relay
 * for a minute at most. SKIP LOCKED keeps relays on several servers from publishing a row twice.
 */
final class OutboxServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        $this->loadMigrationsFrom(__DIR__.'/Database/Migrations');

        if (! $this->app->runningInConsole()) {
            return;
        }

        $this->commands([RelayOutboxCommand::class]);

        $this->callAfterResolving(Schedule::class, static function (Schedule $schedule): void {
            $schedule->command('outbox:relay')->everyFiveSeconds()->withoutOverlapping(1);
            $schedule->command('model:prune', ['--model' => [OutboxMessage::class]])->daily();
        });
    }
}
