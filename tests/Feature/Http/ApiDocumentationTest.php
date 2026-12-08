<?php

declare(strict_types=1);

namespace Tests\Feature\Http;

use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Artisan;
use Modules\Invoices\Presentation\ApiDocs\InvoiceErrorResponses;
use ReflectionClass;
use Tests\TestCase;
use Throwable;

final class ApiDocumentationTest extends TestCase
{
    private const string COMMITTED = 'docs/openapi.json';

    public function testCommittedSpecMatchesTheCode(): void
    {
        $committed = file_get_contents(base_path(self::COMMITTED));
        self::assertIsString($committed);

        self::assertJsonStringEqualsJsonString($committed, $this->generated(), 'docs/openapi.json is stale: run make openapi.');
    }

    public function testEveryPostRequiresAnIdempotencyKey(): void
    {
        $paths = $this->spec()['paths'];

        foreach (['/invoices', '/invoices/{invoiceId}/send'] as $path) {
            $keys = array_values(array_filter(
                $paths[$path]['post']['parameters'] ?? [],
                static fn (array $parameter): bool => $parameter['name'] === 'Idempotency-Key',
            ));

            self::assertCount(1, $keys, $path);
            self::assertSame('header', $keys[0]['in']);
            self::assertTrue($keys[0]['required'] ?? false);
        }
    }

    public function testSendDocumentsEveryAnswer(): void
    {
        $responses = array_keys($this->spec()['paths']['/invoices/{invoiceId}/send']['post']['responses']);

        foreach ([202, 400, 404, 409, 422] as $status) {
            self::assertContains((string) $status, array_map(strval(...), $responses));
        }
    }

    public function testDocumentedErrorStatusesAreTheRenderedOnes(): void
    {
        foreach (InvoiceErrorResponses::RESPONSES as $exception => [$status]) {
            $error = new ReflectionClass($exception)->newInstanceWithoutConstructor();
            self::assertInstanceOf(Throwable::class, $error);

            $response = $this->app->make(ExceptionHandler::class)->render(Request::create('/api/invoices'), $error);

            self::assertSame($status, $response->getStatusCode(), $exception);
        }
    }

    /** @return array{paths: array<string, array<string, array{parameters?: list<array{name: string, in: string, required?: bool}>, responses: array<int|string, mixed>}>>} */
    private function spec(): array
    {
        $spec = json_decode($this->generated(), true, flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($spec);
        self::assertArrayHasKey('paths', $spec);

        /** @var array{paths: array<string, array<string, array{parameters?: list<array{name: string, in: string, required?: bool}>, responses: array<int|string, mixed>}>>} $spec */
        return $spec;
    }

    private function generated(): string
    {
        $path = tempnam(sys_get_temp_dir(), 'openapi');
        self::assertIsString($path);

        self::assertSame(0, Artisan::call('scramble:export', ['--path' => $path]));
        $json = file_get_contents($path);
        unlink($path);
        self::assertIsString($json);

        return $json;
    }
}
