<?php

declare(strict_types=1);

namespace Shared\Idempotency;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\MassPrunable;
use Illuminate\Database\Eloquent\Model;

/**
 * A client's Idempotency-Key with the response it got. Rows older than a day are pruned
 * (`model:prune`, scheduled daily), so a key protects retries for 24 hours.
 */
final class IdempotencyKey extends Model
{
    use MassPrunable;

    protected $fillable = [
        'scope',
        'key',
        'fingerprint',
        'response_status',
        'response_body',
        'response_location',
    ];

    /** @return Builder<self> */
    public function prunable(): Builder
    {
        return self::query()->where('created_at', '<=', now()->subDay());
    }
}
