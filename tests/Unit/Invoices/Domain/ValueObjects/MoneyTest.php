<?php

declare(strict_types=1);

namespace Tests\Unit\Invoices\Domain\ValueObjects;

use Modules\Invoices\Domain\Exceptions\InvalidInvoiceData;
use Modules\Invoices\Domain\ValueObjects\Money;
use PHPUnit\Framework\TestCase;

final class MoneyTest extends TestCase
{
    public function testAdds(): void
    {
        self::assertSame(350, new Money(100)->add(new Money(250))->amount);
        self::assertSame(0, Money::zero()->amount);
    }

    public function testRejectsNegativeAmount(): void
    {
        $this->expectException(InvalidInvoiceData::class);

        new Money(-1);
    }

    public function testAddRejectsOverflow(): void
    {
        $this->expectException(InvalidInvoiceData::class);
        $this->expectExceptionMessage('The invoice total is too large.');

        new Money(PHP_INT_MAX)->add(new Money(1));
    }
}
