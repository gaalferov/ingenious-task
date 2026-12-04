<?php

declare(strict_types=1);

namespace Modules\Invoices\Domain\ValueObjects;

/** The customer as written on the invoice. */
final readonly class Customer
{
    public function __construct(
        public Name $name,
        public Email $email,
    ) {}
}
