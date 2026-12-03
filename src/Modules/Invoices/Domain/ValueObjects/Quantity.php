<?php

declare(strict_types=1);

namespace Modules\Invoices\Domain\ValueObjects;

use Modules\Invoices\Domain\Exceptions\InvalidInvoiceData;

final readonly class Quantity
{
    /** The `quantity` column is a PostgreSQL integer (int4). */
    public const int MAX = 2_147_483_647;

    public function __construct(
        public int $value,
    ) {
        if ($value < 1 || $value > self::MAX) {
            throw InvalidInvoiceData::quantityOutOfRange();
        }
    }
}
