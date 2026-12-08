<?php

declare(strict_types=1);

namespace Shared\Outbox;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\MassPrunable;
use Illuminate\Database\Eloquent\Model;

/**
 * A queued job recorded in the same transaction as the change that needs it, waiting for
 * `outbox:relay` to publish it. Published rows older than a week are pruned (`model:prune`,
 * scheduled daily); unpublished rows are never pruned.
 */
final class OutboxMessage extends Model
{
    use MassPrunable;

    public const null UPDATED_AT = null;

    protected $fillable = [
        'job',
        'payload',
        'published_at',
    ];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'published_at' => 'immutable_datetime',
        ];
    }

    /** @return Builder<self> */
    public function prunable(): Builder
    {
        return self::query()->where('published_at', '<=', now()->subWeek());
    }
}
