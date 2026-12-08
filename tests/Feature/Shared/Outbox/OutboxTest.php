<?php

declare(strict_types=1);

namespace Tests\Feature\Shared\Outbox;

use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Shared\Outbox\Outbox;
use Shared\Outbox\OutboxMessage;
use Tests\TestCase;

final class OutboxTest extends TestCase
{
    public function testAddRecordsAnUnpublishedMessage(): void
    {
        $this->app->make(Outbox::class)->add(new FakeOutboxJob('first'));

        $message = OutboxMessage::query()->sole();

        self::assertSame(FakeOutboxJob::class, $message->job);
        self::assertNull($message->published_at);
    }

    public function testPayloadIsEncrypted(): void
    {
        $this->app->make(Outbox::class)->add(new FakeOutboxJob('secret value'));

        $payload = OutboxMessage::query()->sole()->payload;

        self::assertStringNotContainsString('secret value', $payload);
        self::assertStringContainsString('secret value', Crypt::decryptString($payload));
    }

    public function testAddIsRolledBackWithTheCallersTransaction(): void
    {
        try {
            DB::transaction(function (): void {
                $this->app->make(Outbox::class)->add(new FakeOutboxJob('first'));

                throw new RuntimeException('The caller fails after recording the message.');
            });
        } catch (RuntimeException) {
        }

        self::assertSame(0, OutboxMessage::query()->count());
    }
}
