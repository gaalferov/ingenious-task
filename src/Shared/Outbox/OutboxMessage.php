<?php

declare(strict_types=1);

namespace Shared\Outbox;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\MassPrunable;
use Illuminate\Database\Eloquent\Model;

/**
 * A queued job recorded in the same transaction as the change that needs it, waiting for
 * `outbox:relay` to publish it. `handled_at` is set when the worker is done with the job: it
 * succeeded, or it failed for good and sits in `failed_jobs`. `redeliveries` counts how often
 * `outbox:redeliver` published it again because it was never handled.
 *
 * Pruned daily (`model:prune`): rows handled more than a week ago, and rows never handled even
 * after their redelivery a week after they were published again (reported every hour until
 * then, like `failed_jobs`). Unpublished rows, also a reset row waiting for the relay, and rows
 * still waiting for their redelivery are kept.
 */
final class OutboxMessage extends Model
{
    use MassPrunable;

    public const null UPDATED_AT = null;

    /** Hidden context key that carries the row id into the published job. */
    public const string CONTEXT_KEY = 'outbox_message_id';

    public const int MAX_REDELIVERIES = 1;

    protected $fillable = [
        'job',
        'payload',
        'published_at',
        'handled_at',
        'redeliveries',
    ];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'published_at' => 'immutable_datetime',
            'handled_at' => 'immutable_datetime',
            'redeliveries' => 'integer',
        ];
    }

    /** @return Builder<self> */
    public function prunable(): Builder
    {
        $weekAgo = now()->subWeek();

        return self::query()->where(static function (Builder $query) use ($weekAgo): void {
            $query->where('handled_at', '<=', $weekAgo)
                ->orWhere(static function (Builder $query) use ($weekAgo): void {
                    $query->whereNull('handled_at')
                        ->where('redeliveries', '>=', self::MAX_REDELIVERIES)
                        ->where('published_at', '<=', $weekAgo);
                });
        });
    }
}
