<?php

declare(strict_types=1);

namespace Tests\Feature\Http;

use Illuminate\Support\Str;
use Tests\TestCase;

final class ApiJsonResponseTest extends TestCase
{
    public function testValidationErrorIsJsonWithoutAcceptHeader(): void
    {
        $response = $this->call('POST', '/api/invoices', server: [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_IDEMPOTENCY_KEY' => (string) Str::uuid(),
        ], content: '{}');

        $response->assertUnprocessable()
            ->assertHeader('Content-Type', 'application/json')
            ->assertJsonValidationErrors(['customer_name']);
    }

    public function testMalformedIdIsJsonWithoutAcceptHeader(): void
    {
        $this->get('/api/invoices/not-a-uuid')
            ->assertNotFound()
            ->assertHeader('Content-Type', 'application/json')
            ->assertJsonStructure(['message']);
    }
}
