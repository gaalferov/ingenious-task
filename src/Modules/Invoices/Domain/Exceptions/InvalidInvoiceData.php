<?php

declare(strict_types=1);

namespace Modules\Invoices\Domain\Exceptions;

use DomainException;
use Modules\Invoices\Domain\ValueObjects\Email;
use Modules\Invoices\Domain\ValueObjects\Name;
use Modules\Invoices\Domain\ValueObjects\Quantity;
use Modules\Invoices\Domain\ValueObjects\UnitPrice;

/**
 * Input that breaks an invoice rule. The message is shown to API clients, so it never
 * contains customer data.
 */
final class InvalidInvoiceData extends DomainException
{
    public static function invalidId(): self
    {
        return new self('The invoice id must be a UUID.');
    }

    public static function quantityOutOfRange(): self
    {
        return new self('Quantity must be between 1 and '.Quantity::MAX.'.');
    }

    public static function unitPriceOutOfRange(): self
    {
        return new self('Unit price must be between 1 and '.UnitPrice::MAX.'.');
    }

    public static function negativeAmount(): self
    {
        return new self('An amount cannot be negative.');
    }

    public static function totalTooLarge(): self
    {
        return new self('The invoice total is too large.');
    }

    public static function invalidEmail(): self
    {
        return new self('The customer email must be a valid address of at most '.Email::MAX_LENGTH.' characters.');
    }

    public static function invalidName(): self
    {
        return new self('A name must be 1 to '.Name::MAX_LENGTH.' characters, not blank and without control characters.');
    }
}
