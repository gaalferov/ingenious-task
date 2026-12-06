<?php

declare(strict_types=1);

namespace Modules\Invoices\Domain\ValueObjects;

use Modules\Invoices\Domain\Exceptions\InvalidInvoiceData;

/** A non-negative amount in minor units (cents), no currency. */
final readonly class Money
{
    public function __construct(
        public int $amount,
    ) {
        if ($amount < 0) {
            throw InvalidInvoiceData::negativeAmount();
        }
    }

    public static function zero(): self
    {
        return new self(0);
    }

    /** Refuses a sum above PHP_INT_MAX, which PHP would silently turn into a float. */
    public function add(self $other): self
    {
        if ($other->amount > PHP_INT_MAX - $this->amount) {
            throw InvalidInvoiceData::totalTooLarge();
        }

        return new self($this->amount + $other->amount);
    }
}
