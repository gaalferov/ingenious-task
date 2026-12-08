<?php

declare(strict_types=1);

namespace Tests\Feature\Invoices\Http;

use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\TestCase;

/** Delivery through the Notifications module's real webhook, as the Dummy provider triggers it. */
final class DeliveryWebhookTest extends TestCase
{
    public function testDeliveryMarksASendingInvoiceSentToClient(): void
    {
        $id = $this->sentInvoice();

        $this->deliver($id)->assertNoContent();

        $this->assertInvoiceStatus($id, 'sent-to-client');
    }

    public function testRepeatedDeliveryChangesNothing(): void
    {
        $id = $this->sentInvoice();
        $this->deliver($id)->assertNoContent();
        $log = Log::spy();

        $this->deliver($id)->assertNoContent();

        $this->assertInvoiceStatus($id, 'sent-to-client');
        $log->shouldNotHaveReceived('warning');
    }

    public function testDeliveryForAnUnknownIdIsIgnored(): void
    {
        $this->deliver((string) Str::uuid())->assertNoContent();
    }

    public function testDeliveryForADraftIsIgnoredAndLogged(): void
    {
        $log = Log::spy();
        $id = $this->createInvoice();

        $this->deliver($id)->assertNoContent();

        $this->assertInvoiceStatus($id, 'draft');
        $log->shouldHaveReceived('warning')->once();
    }

    public function testDatabaseErrorAnswers500SoTheProviderRetries(): void
    {
        Exceptions::fake();
        $id = $this->sentInvoice();
        Schema::rename('invoices', 'invoices_unavailable');

        $this->deliver($id)->assertInternalServerError();

        Exceptions::assertReported(QueryException::class);
    }

    private function sentInvoice(): string
    {
        $id = $this->createInvoice();
        $this->postJson("/api/invoices/{$id}/send", [], ['Idempotency-Key' => (string) Str::uuid()])->assertAccepted();

        return $id;
    }

    private function createInvoice(): string
    {
        $id = $this->postJson('/api/invoices', [
            'customer_name' => 'Jane Doe',
            'customer_email' => 'jane@example.com',
            'product_lines' => [['product_name' => 'Hosting', 'quantity' => 2, 'unit_price' => 1500]],
        ], ['Idempotency-Key' => (string) Str::uuid()])->assertCreated()->json('data.id');

        self::assertIsString($id);

        return $id;
    }

    /** @return TestResponse<Response> */
    private function deliver(string $id): TestResponse
    {
        return $this->get(route('notification.hook', ['action' => 'delivered', 'reference' => $id]));
    }

    private function assertInvoiceStatus(string $id, string $status): void
    {
        $this->getJson("/api/invoices/{$id}")->assertOk()->assertJsonPath('data.status', $status);
    }
}
