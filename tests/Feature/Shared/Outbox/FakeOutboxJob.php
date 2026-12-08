<?php

declare(strict_types=1);

namespace Tests\Feature\Shared\Outbox;

use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

final class FakeOutboxJob implements ShouldQueue
{
    use Queueable;

    public function __construct(
        public string $value,
    ) {}

    public function handle(): void {}
}
