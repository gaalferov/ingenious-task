<?php

declare(strict_types=1);

namespace Modules\Invoices\Domain;

use Modules\Invoices\Domain\ValueObjects\Money;
use Modules\Invoices\Domain\ValueObjects\Name;
use Modules\Invoices\Domain\ValueObjects\Quantity;
use Modules\Invoices\Domain\ValueObjects\UnitPrice;

/** A value object: nothing addresses a single line, so it has no identity of its own. */
final readonly class ProductLine
{
    public function __construct(
        public Name $productName,
        public Quantity $quantity,
        public UnitPrice $unitPrice,
    ) {}

    public function totalUnitPrice(): Money
    {
        return $this->unitPrice->times($this->quantity);
    }
}
