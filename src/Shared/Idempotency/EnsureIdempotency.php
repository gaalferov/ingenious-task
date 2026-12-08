<?php

declare(strict_types=1);

namespace Shared\Idempotency;

use Closure;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * Requires an Idempotency-Key header and answers a repeated request with the first
 * response instead of running it again.
 *
 * The key must be a UUID, bare or quoted as in the IETF draft's examples, and is compared in
 * lower case. The project has no authentication, so all clients share one key space per path;
 * a fixed format rules out trivial keys such as "1" that two clients would both pick.
 *
 * The key row is inserted in the same database transaction as the request's own work, so
 * the key and the work commit together or not at all. A parallel request with the same key
 * waits on the unique index (PostgreSQL ON CONFLICT DO NOTHING) until the first one commits,
 * then replays it. The whole request runs inside that transaction: a route behind this
 * middleware must not call the network.
 */
final readonly class EnsureIdempotency
{
    /** The route middleware alias. */
    public const string ALIAS = 'idempotent';

    public const string HEADER = 'Idempotency-Key';

    public function __construct(
        private ConnectionInterface $db,
    ) {}

    /** @param Closure(Request): Response $next */
    public function handle(Request $request, Closure $next): Response
    {
        $key = $this->key($request);

        if ($key === null) {
            return new JsonResponse(
                ['message' => 'The Idempotency-Key header is required and must be a UUID.'],
                Response::HTTP_BAD_REQUEST,
            );
        }

        $scope = "{$request->method()} {$request->path()}";
        $fingerprint = hash('sha256', "{$request->method()} {$request->getRequestUri()}\n{$request->getContent()}");

        return $this->claimAndRun($request, $next, $scope, $key, $fingerprint)
            ?? $this->replay($scope, $key, $fingerprint);
    }

    /** The key as a lower-case UUID without quotes; null when the header is missing or not a UUID. */
    private function key(Request $request): ?string
    {
        $header = $request->header(self::HEADER);

        if (! is_string($header)) {
            return null;
        }

        $key = Str::of($header)->unwrap('"')->lower();

        return $key->isUuid() ? $key->value() : null;
    }

    /**
     * Runs the request in one transaction together with the claimed key. Null when the key is
     * taken already. Every exit rolls back to the level found on entry, never below it, so a
     * caller's transaction (a test's, for example) stays intact.
     *
     * @param  Closure(Request): Response  $next
     */
    private function claimAndRun(Request $request, Closure $next, string $scope, string $key, string $fingerprint): ?Response
    {
        $level = $this->db->transactionLevel();
        $this->db->beginTransaction();

        try {
            if (! $this->claim($scope, $key, $fingerprint)) {
                $this->rollBackTo($level);

                return null;
            }

            $response = $next($request);

            if (! $response->isSuccessful()) {
                $this->rollBackTo($level);

                return $response;
            }

            $this->remember($scope, $key, $response);
            $this->db->commit();

            return $response;
        } catch (Throwable $e) {
            $this->rollBackTo($level);

            throw $e;
        }
    }

    private function rollBackTo(int $level): void
    {
        while ($this->db->transactionLevel() > $level) {
            $this->db->rollBack();
        }
    }

    /** False when the key exists already: committed by an earlier request, or just now by a parallel one. */
    private function claim(string $scope, string $key, string $fingerprint): bool
    {
        $now = now();

        return IdempotencyKey::query()->insertOrIgnore([
            'scope' => $scope,
            'key' => $key,
            'fingerprint' => $fingerprint,
            'created_at' => $now,
            'updated_at' => $now,
        ]) === 1;
    }

    private function remember(string $scope, string $key, Response $response): void
    {
        IdempotencyKey::query()
            ->where('scope', $scope)
            ->where('key', $key)
            ->update([
                'response_status' => $response->getStatusCode(),
                'response_body' => (string) $response->getContent(),
                'response_location' => $response->headers->get('Location'),
                'updated_at' => now(),
            ]);
    }

    private function replay(string $scope, string $key, string $fingerprint): Response
    {
        $stored = IdempotencyKey::query()
            ->where('scope', $scope)
            ->where('key', $key)
            ->firstOrFail();

        if (! hash_equals($stored->fingerprint, $fingerprint)) {
            return new JsonResponse(
                ['message' => 'This Idempotency-Key was already used with a different request.'],
                Response::HTTP_UNPROCESSABLE_ENTITY,
            );
        }

        $headers = ['Content-Type' => 'application/json', 'Idempotent-Replayed' => 'true'];

        if ($stored->response_location !== null) {
            $headers['Location'] = $stored->response_location;
        }

        return new Response((string) $stored->response_body, (int) $stored->response_status, $headers);
    }
}
