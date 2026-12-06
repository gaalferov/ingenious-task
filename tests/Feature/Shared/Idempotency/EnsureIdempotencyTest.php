<?php

declare(strict_types=1);

namespace Tests\Feature\Shared\Idempotency;

use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Console\Kernel as ConsoleKernel;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Shared\Idempotency\IdempotencyKey;
use Symfony\Component\HttpFoundation\Response;
use Tests\TestCase;

final class EnsureIdempotencyTest extends TestCase
{
    private const string KEY_REQUIRED = 'The Idempotency-Key header is required and must be a UUID.';

    private const string KEY_REUSED = 'This Idempotency-Key was already used with a different request.';

    private static int $calls = 0;

    protected function setUp(): void
    {
        parent::setUp();

        self::$calls = 0;

        Route::post('/api/test/idempotent', static function (Request $request): JsonResponse {
            $request->validate(['name' => ['required', 'string']]);
            self::$calls++;

            return new JsonResponse(['call' => self::$calls], 201, ['Location' => '/api/test/idempotent/1']);
        })->middleware('idempotent');

        Route::post('/api/test/other', static fn (): JsonResponse => new JsonResponse(['other' => true], 201))
            ->middleware('idempotent');

        Route::post('/api/test/failing', static function (): never {
            self::$calls++;

            throw new RuntimeException('Failure inside the request.');
        })->middleware('idempotent');
    }

    public function testMissingKeyIsRejected(): void
    {
        $this->postJson('/api/test/idempotent', ['name' => 'first'])
            ->assertStatus(400)
            ->assertExactJson(['message' => self::KEY_REQUIRED]);

        self::assertSame(0, self::$calls);
        self::assertSame(0, IdempotencyKey::query()->count());
    }

    #[DataProvider('malformedKeys')]
    public function testMalformedKeyIsRejected(string $key): void
    {
        $this->send('/api/test/idempotent', ['name' => 'first'], $key)
            ->assertStatus(400)
            ->assertExactJson(['message' => self::KEY_REQUIRED]);

        self::assertSame(0, self::$calls);
    }

    /** @return iterable<string, array{string}> */
    public static function malformedKeys(): iterable
    {
        yield 'empty' => [''];
        yield 'not a UUID' => ['create-invoice-1'];
        yield 'UUID without dashes' => ['0193b5c27c1a7000800000000000000a'];
        yield 'UUID with a trailing character' => ['0193b5c2-7c1a-7000-8000-00000000000a1'];
        yield 'not ASCII' => ['ключ'];
    }

    public function testQuotedKeyIsTheSameKeyAsTheBareOne(): void
    {
        $key = (string) Str::uuid();

        $this->send('/api/test/idempotent', ['name' => 'first'], "\"{$key}\"")->assertCreated();

        $this->send('/api/test/idempotent', ['name' => 'first'], $key)
            ->assertCreated()
            ->assertHeader('Idempotent-Replayed', 'true');

        self::assertSame([$key], IdempotencyKey::query()->pluck('key')->all());
    }

    public function testKeyIsComparedInLowerCase(): void
    {
        $key = (string) Str::uuid();

        $this->send('/api/test/idempotent', ['name' => 'first'], strtoupper($key))->assertCreated();

        $this->send('/api/test/idempotent', ['name' => 'first'], $key)
            ->assertCreated()
            ->assertHeader('Idempotent-Replayed', 'true');

        self::assertSame(1, self::$calls);
    }

    public function testRepeatedRequestReplaysTheFirstResponse(): void
    {
        $key = (string) Str::uuid();

        $this->send('/api/test/idempotent', ['name' => 'first'], $key)
            ->assertCreated()
            ->assertHeaderMissing('Idempotent-Replayed');

        $this->send('/api/test/idempotent', ['name' => 'first'], $key)
            ->assertCreated()
            ->assertHeader('Idempotent-Replayed', 'true')
            ->assertHeader('Location', '/api/test/idempotent/1')
            ->assertExactJson(['call' => 1]);

        self::assertSame(1, self::$calls);
        self::assertSame(1, IdempotencyKey::query()->count());
    }

    public function testSameKeyWithDifferentBodyIsRejected(): void
    {
        $key = (string) Str::uuid();

        $this->send('/api/test/idempotent', ['name' => 'first'], $key)->assertCreated();

        $this->send('/api/test/idempotent', ['name' => 'second'], $key)
            ->assertUnprocessable()
            ->assertExactJson(['message' => self::KEY_REUSED]);

        self::assertSame(1, self::$calls);
    }

    public function testSameKeyWithDifferentQueryStringIsRejected(): void
    {
        $key = (string) Str::uuid();

        $this->send('/api/test/idempotent?variant=1', ['name' => 'first'], $key)->assertCreated();

        $this->send('/api/test/idempotent?variant=2', ['name' => 'first'], $key)
            ->assertUnprocessable()
            ->assertExactJson(['message' => self::KEY_REUSED]);
    }

    public function testDatabaseErrorWhileClaimingRollsBackOnlyItsOwnTransaction(): void
    {
        $path = '/api/test/'.str_repeat('x', 600);
        Route::post($path, static fn (): JsonResponse => new JsonResponse(['ok' => true], 201))->middleware('idempotent');

        $level = DB::transactionLevel();

        $this->send($path, [], (string) Str::uuid())->assertInternalServerError();

        self::assertSame($level, DB::transactionLevel());
        self::assertSame(0, IdempotencyKey::query()->count());
    }

    public function testFailedResponseLeavesTheKeyFree(): void
    {
        $key = (string) Str::uuid();

        $this->send('/api/test/idempotent', [], $key)->assertUnprocessable();

        self::assertSame(0, IdempotencyKey::query()->count());

        $this->send('/api/test/idempotent', ['name' => 'first'], $key)
            ->assertCreated()
            ->assertExactJson(['call' => 1]);
    }

    public function testServerErrorLeavesTheKeyFree(): void
    {
        $key = (string) Str::uuid();

        $this->send('/api/test/failing', [], $key)->assertInternalServerError();
        $this->send('/api/test/failing', [], $key)->assertInternalServerError();

        self::assertSame(2, self::$calls);
        self::assertSame(0, IdempotencyKey::query()->count());
    }

    public function testSameKeyOnAnotherPathIsIndependent(): void
    {
        $key = (string) Str::uuid();

        $this->send('/api/test/idempotent', ['name' => 'first'], $key)->assertCreated();

        $this->send('/api/test/other', ['name' => 'first'], $key)
            ->assertCreated()
            ->assertHeaderMissing('Idempotent-Replayed')
            ->assertExactJson(['other' => true]);
    }

    public function testPruneRemovesKeysOlderThanOneDay(): void
    {
        IdempotencyKey::query()->insert([
            $this->storedKey('old', now()->subDay()->subMinute()->toDateTimeString()),
            $this->storedKey('fresh', now()->toDateTimeString()),
        ]);

        self::assertSame(0, Artisan::call('model:prune', ['--model' => [IdempotencyKey::class]]));

        self::assertSame(['fresh'], IdempotencyKey::query()->pluck('key')->all());
    }

    public function testExpiredKeysArePrunedDaily(): void
    {
        $this->app->make(ConsoleKernel::class)->bootstrap();

        $prunes = array_values(array_filter(
            $this->app->make(Schedule::class)->events(),
            static fn (Event $event): bool => str_contains((string) $event->command, 'model:prune')
                && str_contains((string) $event->command, 'IdempotencyKey'),
        ));

        self::assertCount(1, $prunes);
        self::assertSame('0 0 * * *', $prunes[0]->expression);
    }

    /**
     * @param  array<string, string>  $body
     * @return TestResponse<Response>
     */
    private function send(string $uri, array $body, string $key): TestResponse
    {
        return $this->postJson($uri, $body, ['Idempotency-Key' => $key]);
    }

    /** @return array<string, int|string> */
    private function storedKey(string $key, string $createdAt): array
    {
        return [
            'scope' => 'POST api/test/idempotent',
            'key' => $key,
            'fingerprint' => str_repeat('0', 64),
            'response_status' => 201,
            'response_body' => '{}',
            'created_at' => $createdAt,
            'updated_at' => $createdAt,
        ];
    }
}
