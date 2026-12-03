<?php

declare(strict_types=1);

namespace Modules\Invoices\Infrastructure\Providers;

use Illuminate\Support\ServiceProvider;
use Modules\Invoices\Domain\InvoiceRepository;
use Modules\Invoices\Infrastructure\Persistence\EloquentInvoiceRepository;

/**
 * Not deferred on purpose: a deferred provider boots only when one of its services is
 * resolved, so the module's migrations and routes would never be loaded.
 */
final class InvoicesServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->bind(InvoiceRepository::class, EloquentInvoiceRepository::class);
    }

    public function boot(): void
    {
        $this->loadMigrationsFrom(__DIR__.'/../Database/Migrations');
    }
}
