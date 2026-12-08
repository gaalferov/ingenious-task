<?php

declare(strict_types=1);

namespace Shared\Outbox;

use Illuminate\Contracts\Encryption\Encrypter;
use Illuminate\Contracts\Queue\ShouldQueue;

/**
 * Transactional outbox: records a queued job in the database instead of pushing it to the
 * queue. Call it inside the transaction that makes the change the job follows up on; the
 * job then exists if and only if the change commits. `outbox:relay` publishes it to the
 * queue afterwards, so the transaction never writes to the broker, and `outbox:redeliver`
 * publishes it once more if the worker never handled it.
 *
 * The job is stored serialized, as Laravel's queue stores it, and encrypted with the app key
 * (authenticated encryption): the relay unserializes only payloads this application wrote, so
 * a row changed in the database cannot smuggle in an object. A job may carry scalar and array
 * properties only: the relay allows its own class and no other.
 */
final readonly class Outbox
{
    public function __construct(
        private Encrypter $encrypter,
    ) {}

    public function add(ShouldQueue $job): void
    {
        OutboxMessage::query()->create([
            'job' => $job::class,
            'payload' => $this->encrypter->encryptString(serialize(clone $job)),
        ]);
    }
}
