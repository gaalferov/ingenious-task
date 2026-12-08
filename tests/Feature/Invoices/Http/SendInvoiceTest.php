<?php

declare(strict_types=1);

namespace Tests\Feature\Invoices\Http;

use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Modules\Invoices\Application\Jobs\NotifyCustomer;
use Shared\Outbox\OutboxMessage;
use Symfony\Component\HttpFoundation\Response;
use Tests\TestCase;

final class SendInvoiceTest extends TestCase
{
    public function testSendAnswersAcceptedAndRecordsOneNotification(): void
    {
        $id = $this->createInvoice();

        $this->send($id)
            ->assertAccepted()
            ->assertJsonPath('data.id', $id)
            ->assertJsonPath('data.status', 'sending');

        $message = OutboxMessage::query()->sole();
        self::assertSame(NotifyCustomer::class, $message->job);
        self::assertStringContainsString($id, Crypt::decryptString($message->payload));
        self::assertNull($message->published_at);
    }

    public function testSendingAnInvoiceThatIsNotDraftIsAConflict(): void
    {
        $id = $this->createInvoice();
        $this->send($id)->assertAccepted();

        $this->send($id)
            ->assertConflict()
            ->assertJsonPath('message', 'An invoice cannot move from sending to sending.');

        self::assertSame(1, OutboxMessage::query()->count());
    }

    public function testSendingADeliveredInvoiceIsAConflict(): void
    {
        $id = $this->createInvoice();
        $this->send($id)->assertAccepted();
        $this->get(route('notification.hook', ['action' => 'delivered', 'reference' => $id]))->assertNoContent();

        $this->send($id)
            ->assertConflict()
            ->assertJsonPath('message', 'An invoice cannot move from sent-to-client to sending.');

        self::assertSame(1, OutboxMessage::query()->count());
    }

    public function testSendingAnInvoiceWithoutLinesIsUnprocessable(): void
    {
        $id = $this->createInvoice([]);

        $this->send($id)
            ->assertUnprocessable()
            ->assertJsonPath('message', 'An invoice without product lines cannot be sent.');

        $this->assertStillDraft($id);
        self::assertSame(0, OutboxMessage::query()->count());
    }

    public function testUnknownInvoiceIsNotFound(): void
    {
        $this->send((string) Str::uuid())->assertNotFound();
    }

    public function testMalformedIdIsNotFound(): void
    {
        $this->send('not-a-uuid')->assertNotFound();
    }

    public function testSendRequiresIdempotencyKey(): void
    {
        $id = $this->createInvoice();

        $this->postJson("/api/invoices/{$id}/send")->assertStatus(400);

        $this->assertStillDraft($id);
        self::assertSame(0, OutboxMessage::query()->count());
    }

    public function testRepeatedSendWithTheSameKeyIsReplayed(): void
    {
        $id = $this->createInvoice();
        $key = (string) Str::uuid();

        $this->send($id, $key)->assertAccepted();

        $this->send($id, $key)
            ->assertAccepted()
            ->assertHeader('Idempotent-Replayed', 'true')
            ->assertJsonPath('data.status', 'sending');

        self::assertSame(1, OutboxMessage::query()->count());
    }

    public function testFailedOutboxInsertLeavesTheInvoiceDraft(): void
    {
        $id = $this->createInvoice();
        Schema::drop('outbox_messages');

        $this->send($id)->assertInternalServerError();

        $this->assertStillDraft($id);
        $this->assertDatabaseCount('idempotency_keys', 1);
    }

    /** @param list<array<string, mixed>>|null $productLines */
    private function createInvoice(?array $productLines = null): string
    {
        $id = $this->postJson('/api/invoices', [
            'customer_name' => 'Jane Doe',
            'customer_email' => 'jane@example.com',
            'product_lines' => $productLines ?? [['product_name' => 'Hosting', 'quantity' => 2, 'unit_price' => 1500]],
        ], ['Idempotency-Key' => (string) Str::uuid()])->assertCreated()->json('data.id');

        self::assertIsString($id);

        return $id;
    }

    /** @return TestResponse<Response> */
    private function send(string $id, ?string $key = null): TestResponse
    {
        return $this->postJson("/api/invoices/{$id}/send", [], ['Idempotency-Key' => $key ?? (string) Str::uuid()]);
    }

    private function assertStillDraft(string $id): void
    {
        $this->getJson("/api/invoices/{$id}")->assertOk()->assertJsonPath('data.status', 'draft');
    }
}
