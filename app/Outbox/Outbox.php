<?php

declare(strict_types=1);

namespace App\Outbox;

use App\Models\OutboxMessage;
use Illuminate\Contracts\Queue\ShouldQueue;

/**
 * Transactional outbox: records a queued job in the database instead of pushing it to the
 * queue. Call it inside the transaction that makes the change the job follows up on; the
 * job then exists if and only if the change commits. `outbox:relay` publishes it to the
 * queue afterwards, so the transaction never writes to the broker.
 *
 * The job is stored serialized, as Laravel's queue stores it. It may carry scalar and
 * array properties only: the relay unserializes it with its own class as the only allowed one.
 */
final readonly class Outbox
{
    public function add(ShouldQueue $job): void
    {
        OutboxMessage::query()->create([
            'job' => $job::class,
            'payload' => serialize(clone $job),
        ]);
    }
}
