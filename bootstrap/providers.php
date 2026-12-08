<?php

use Modules\Invoices\Infrastructure\Providers\InvoicesServiceProvider;
use Modules\Notifications\Infrastructure\Providers\NotificationServiceProvider;
use Shared\Idempotency\IdempotencyServiceProvider;
use Shared\Outbox\OutboxServiceProvider;

return [
    IdempotencyServiceProvider::class,
    OutboxServiceProvider::class,
    NotificationServiceProvider::class,
    InvoicesServiceProvider::class,
];
