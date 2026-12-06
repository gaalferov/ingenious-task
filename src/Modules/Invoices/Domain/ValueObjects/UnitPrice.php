<?php

declare(strict_types=1);

namespace Modules\Invoices\Domain\ValueObjects;

use Modules\Invoices\Domain\Exceptions\InvalidInvoiceData;

/** A positive price in minor units (cents). */
final readonly class UnitPrice
{
    /** The `unit_price` column is a PostgreSQL integer (int4). */
    public const int MAX = 2_147_483_647;

    public function __construct(
        public int $value,
    ) {
        if ($value < 1 || $value > self::MAX) {
            throw InvalidInvoiceData::unitPriceOutOfRange();
        }
    }

    /** Both factors are at most 2^31 - 1, so the product always fits in a 64-bit int. */
    public function times(Quantity $quantity): Money
    {
        return new Money($this->value * $quantity->value);
    }
}
