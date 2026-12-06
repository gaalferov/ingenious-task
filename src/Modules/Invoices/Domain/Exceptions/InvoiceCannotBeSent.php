<?php

declare(strict_types=1);

namespace Modules\Invoices\Domain\Exceptions;

use DomainException;

final class InvoiceCannotBeSent extends DomainException
{
    public static function withoutProductLines(): self
    {
        return new self('An invoice without product lines cannot be sent.');
    }
}
