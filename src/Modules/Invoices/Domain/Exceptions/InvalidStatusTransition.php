<?php

declare(strict_types=1);

namespace Modules\Invoices\Domain\Exceptions;

use DomainException;
use Modules\Invoices\Domain\Enums\InvoiceStatus;

final class InvalidStatusTransition extends DomainException
{
    public static function from(InvoiceStatus $from, InvoiceStatus $to): self
    {
        return new self("An invoice cannot move from {$from->value} to {$to->value}.");
    }
}
