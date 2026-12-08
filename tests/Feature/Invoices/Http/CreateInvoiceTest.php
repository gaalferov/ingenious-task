<?php

declare(strict_types=1);

namespace Tests\Feature\Invoices\Http;

use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\HttpFoundation\Response;
use Tests\TestCase;

final class CreateInvoiceTest extends TestCase
{
    public function testCreatesDraftInvoiceWithProductLines(): void
    {
        $response = $this->create(self::payload())->assertCreated();
        $id = $response->json('data.id');
        self::assertIsString($id);

        $response
            ->assertHeader('Location', route('invoices.show', ['invoiceId' => $id]))
            ->assertJsonPath('data.status', 'draft')
            ->assertJsonPath('data.customer_name', 'Jane Doe')
            ->assertJsonPath('data.customer_email', 'jane@example.com')
            ->assertJsonPath('data.product_lines.0', [
                'product_name' => 'Hosting',
                'quantity' => 2,
                'unit_price' => 1500,
                'total_unit_price' => 3000,
            ])
            ->assertJsonPath('data.total_price', 3000);

        $this->assertDatabaseHas('invoices', ['id' => $id, 'status' => 'draft']);
        $this->assertDatabaseHas('invoice_product_lines', ['invoice_id' => $id, 'name' => 'Hosting', 'position' => 0]);
    }

    /** @param array<string, mixed> $payload */
    #[DataProvider('payloadsWithoutProductLines')]
    public function testCreatesInvoiceWithoutProductLines(array $payload): void
    {
        $this->create($payload)
            ->assertCreated()
            ->assertJsonPath('data.product_lines', [])
            ->assertJsonPath('data.total_price', 0);
    }

    /** @return iterable<string, array{array<string, mixed>}> */
    public static function payloadsWithoutProductLines(): iterable
    {
        yield 'key absent' => [['customer_name' => 'Jane Doe', 'customer_email' => 'jane@example.com']];
        yield 'empty list' => [self::payload(['product_lines' => []])];
    }

    /** @param array<string, mixed> $override */
    #[DataProvider('invalidInput')]
    public function testRejectsInvalidInput(array $override, string $errorKey): void
    {
        $this->create(self::payload($override))
            ->assertUnprocessable()
            ->assertJsonValidationErrors([$errorKey]);

        $this->assertDatabaseCount('invoices', 0);
    }

    /** @return iterable<string, array{array<string, mixed>, string}> */
    public static function invalidInput(): iterable
    {
        yield 'zero quantity' => [self::withLine(['quantity' => 0]), 'product_lines.0.quantity'];
        yield 'negative unit price' => [self::withLine(['unit_price' => -5]), 'product_lines.0.unit_price'];
        yield 'quantity above the column range' => [self::withLine(['quantity' => 2_147_483_648]), 'product_lines.0.quantity'];
        yield 'quantity as a numeric string' => [self::withLine(['quantity' => '2']), 'product_lines.0.quantity'];
        yield 'quantity as a float' => [self::withLine(['quantity' => 2.5]), 'product_lines.0.quantity'];
        yield 'product lines as a string' => [['product_lines' => 'abc'], 'product_lines'];
        yield 'missing product name' => [self::withLine(['product_name' => null]), 'product_lines.0.product_name'];
        yield 'blank product name' => [self::withLine(['product_name' => '   ']), 'product_lines.0.product_name'];
        yield 'missing customer email' => [['customer_email' => null], 'customer_email'];
        yield 'malformed customer email' => [['customer_email' => 'not-an-email'], 'customer_email'];
        yield 'blank customer name' => [['customer_name' => '   '], 'customer_name'];
        yield 'customer name of 256 multibyte characters' => [['customer_name' => str_repeat('ж', 256)], 'customer_name'];
        yield 'product name of 256 multibyte characters' => [self::withLine(['product_name' => str_repeat('ж', 256)]), 'product_lines.0.product_name'];
        yield 'customer name with a NUL byte' => [['customer_name' => "Jane\0Doe"], 'customer_name'];
        yield 'product name with a control character' => [self::withLine(['product_name' => "Host\x07ing"]), 'product_lines.0.product_name'];
    }

    public function testIgnoresFieldsFromTheQueryString(): void
    {
        $payload = self::payload();
        unset($payload['customer_name']);

        $this->postJson('/api/invoices?customer_name=Alice', $payload, ['Idempotency-Key' => (string) Str::uuid()])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['customer_name']);
    }

    public function testJsonBodyWithoutJsonContentTypeIsRejected(): void
    {
        $this->call('POST', '/api/invoices', server: [
            'CONTENT_TYPE' => 'text/plain',
            'HTTP_ACCEPT' => 'application/json',
            'HTTP_IDEMPOTENCY_KEY' => (string) Str::uuid(),
        ], content: json_encode([
            'customer_name' => 'Jane Doe',
            'customer_email' => 'jane@example.com',
            'product_lines' => '',
        ], JSON_THROW_ON_ERROR))
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['customer_name', 'customer_email']);

        $this->assertDatabaseCount('invoices', 0);
    }

    public function testRejectsFormEncodedBody(): void
    {
        $this->post('/api/invoices', ['customer_name' => 'Jane Doe', 'customer_email' => 'jane@example.com'], [
            'Accept' => 'application/json',
            'Idempotency-Key' => (string) Str::uuid(),
        ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['customer_name', 'customer_email']);

        $this->assertDatabaseCount('invoices', 0);
    }

    public function testAcceptsNamesOf255MultibyteCharacters(): void
    {
        $name = str_repeat('ж', 255);

        $this->create(self::payload([
            'customer_name' => $name,
            'product_lines' => [['product_name' => $name, 'quantity' => 1, 'unit_price' => 1]],
        ]))
            ->assertCreated()
            ->assertJsonPath('data.customer_name', $name)
            ->assertJsonPath('data.product_lines.0.product_name', $name);
    }

    public function testRejectsTotalThatOverflows(): void
    {
        $line = ['product_name' => 'Hosting', 'quantity' => 2_147_483_647, 'unit_price' => 2_147_483_647];

        $this->create(self::payload(['product_lines' => [$line, $line, $line]]))
            ->assertUnprocessable()
            ->assertJsonPath('message', 'The invoice total is too large.');

        $this->assertDatabaseCount('invoices', 0);
    }

    public function testRequiresIdempotencyKey(): void
    {
        $this->postJson('/api/invoices', self::payload())->assertStatus(400);

        $this->assertDatabaseCount('invoices', 0);
    }

    public function testRepeatedRequestCreatesOneInvoice(): void
    {
        $key = (string) Str::uuid();

        $first = $this->create(self::payload(), $key)->assertCreated();

        $this->create(self::payload(), $key)
            ->assertCreated()
            ->assertHeader('Idempotent-Replayed', 'true')
            ->assertJsonPath('data.id', $first->json('data.id'));

        $this->assertDatabaseCount('invoices', 1);
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return TestResponse<Response>
     */
    private function create(array $payload, ?string $key = null): TestResponse
    {
        return $this->postJson('/api/invoices', $payload, ['Idempotency-Key' => $key ?? (string) Str::uuid()]);
    }

    /**
     * @param  array<string, mixed>  $override
     * @return array<string, mixed>
     */
    private static function payload(array $override = []): array
    {
        return [
            'customer_name' => 'Jane Doe',
            'customer_email' => 'jane@example.com',
            'product_lines' => [
                ['product_name' => 'Hosting', 'quantity' => 2, 'unit_price' => 1500],
            ],
            ...$override,
        ];
    }

    /**
     * @param  array<string, mixed>  $lineOverride
     * @return array<string, mixed>
     */
    private static function withLine(array $lineOverride): array
    {
        return ['product_lines' => [[
            'product_name' => 'Hosting',
            'quantity' => 2,
            'unit_price' => 1500,
            ...$lineOverride,
        ]]];
    }
}
