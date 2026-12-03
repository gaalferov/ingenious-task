<?php

declare(strict_types=1);

namespace Modules\Invoices\Domain\ValueObjects;

use Modules\Invoices\Domain\Exceptions\InvalidInvoiceData;
use Ramsey\Uuid\Uuid;

final readonly class InvoiceId
{
    private function __construct(
        public string $value,
    ) {}

    public static function fromString(string $value): self
    {
        if (! Uuid::isValid($value)) {
            throw InvalidInvoiceData::invalidId();
        }

        return new self(strtolower($value));
    }
}
