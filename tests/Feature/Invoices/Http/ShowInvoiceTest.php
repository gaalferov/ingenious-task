<?php

declare(strict_types=1);

namespace Tests\Feature\Invoices\Http;

use Illuminate\Support\Str;
use Tests\TestCase;

final class ShowInvoiceTest extends TestCase
{
    public function testShowsInvoiceInTheTaskFormat(): void
    {
        $id = $this->createInvoice();

        $this->getJson(route('invoices.show', ['invoiceId' => $id]))
            ->assertOk()
            ->assertExactJson([
                'data' => [
                    'id' => $id,
                    'status' => 'draft',
                    'customer_name' => 'Jane Doe',
                    'customer_email' => 'jane@example.com',
                    'product_lines' => [
                        ['product_name' => 'Hosting', 'quantity' => 2, 'unit_price' => 1500, 'total_unit_price' => 3000],
                        ['product_name' => 'Domain', 'quantity' => 1, 'unit_price' => 500, 'total_unit_price' => 500],
                    ],
                    'total_price' => 3500,
                ],
            ]);
    }

    public function testUnknownInvoiceReturnsNotFound(): void
    {
        $id = Str::uuid7()->toString();

        $this->getJson(route('invoices.show', ['invoiceId' => $id]))
            ->assertNotFound()
            ->assertJsonPath('message', "Invoice {$id} not found.");
    }

    public function testMalformedIdReturnsNotFound(): void
    {
        $this->getJson('/api/invoices/not-a-uuid')->assertNotFound();
    }

    public function testUpperCaseIdFindsTheInvoice(): void
    {
        $id = $this->createInvoice();

        $this->getJson('/api/invoices/'.strtoupper($id))
            ->assertOk()
            ->assertJsonPath('data.id', $id);
    }

    private function createInvoice(): string
    {
        $id = $this->postJson('/api/invoices', [
            'customer_name' => 'Jane Doe',
            'customer_email' => 'jane@example.com',
            'product_lines' => [
                ['product_name' => 'Hosting', 'quantity' => 2, 'unit_price' => 1500],
                ['product_name' => 'Domain', 'quantity' => 1, 'unit_price' => 500],
            ],
        ], ['Idempotency-Key' => (string) Str::uuid()])->assertCreated()->json('data.id');

        self::assertIsString($id);

        return $id;
    }
}
