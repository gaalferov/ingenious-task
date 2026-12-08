<?php

declare(strict_types=1);

namespace Shared\Idempotency;

use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Routing\Router;
use Illuminate\Support\ServiceProvider;

/** Wires idempotency: its table, the `idempotent` route middleware and the daily pruning of old keys. */
final class IdempotencyServiceProvider extends ServiceProvider
{
    public function boot(Router $router): void
    {
        $this->loadMigrationsFrom(__DIR__.'/Database/Migrations');
        $router->aliasMiddleware(EnsureIdempotency::ALIAS, EnsureIdempotency::class);

        $this->callAfterResolving(Schedule::class, static function (Schedule $schedule): void {
            $schedule->command('model:prune', ['--model' => [IdempotencyKey::class]])->daily();
        });
    }
}
