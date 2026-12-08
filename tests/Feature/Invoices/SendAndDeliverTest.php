<?php

declare(strict_types=1);

namespace Tests\Feature\Invoices;

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Str;
use Modules\Notifications\Infrastructure\Drivers\DriverInterface;
use Shared\Outbox\OutboxMessage;
use Tests\TestCase;

/**
 * The whole workflow: create, send, the relay publishes the notification (the `sync` queue in
 * tests runs it at once, through the real Notifications facade), the provider confirms through
 * the webhook, and the invoice is `sent-to-client`.
 */
final class SendAndDeliverTest extends TestCase
{
    public function testCreatedInvoiceIsSentAndDelivered(): void
    {
        $driver = new class implements DriverInterface
        {
            /** @var list<array{string, string}> */
            public array $sent = [];

            public function send(string $toEmail, string $subject, string $message, string $reference): void
            {
                $this->sent[] = [$toEmail, $reference];
            }
        };
        $this->app->instance(DriverInterface::class, $driver);

        $id = $this->postJson('/api/invoices', [
            'customer_name' => 'Jane Doe',
            'customer_email' => 'jane@example.com',
            'product_lines' => [['product_name' => 'Hosting', 'quantity' => 2, 'unit_price' => 1500]],
        ], ['Idempotency-Key' => (string) Str::uuid()])->assertCreated()->json('data.id');
        self::assertIsString($id);

        $this->postJson("/api/invoices/{$id}/send", [], ['Idempotency-Key' => (string) Str::uuid()])->assertAccepted();
        self::assertSame([], $driver->sent);

        self::assertSame(0, Artisan::call('outbox:relay'));
        self::assertSame([['jane@example.com', $id]], $driver->sent);
        self::assertNotNull(OutboxMessage::query()->sole()->handled_at);

        $this->get(route('notification.hook', ['action' => 'delivered', 'reference' => $id]))->assertNoContent();

        $this->getJson("/api/invoices/{$id}")->assertOk()->assertJsonPath('data.status', 'sent-to-client');
    }
}
