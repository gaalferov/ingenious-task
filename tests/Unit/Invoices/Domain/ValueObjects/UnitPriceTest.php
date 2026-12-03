<?php

declare(strict_types=1);

namespace Tests\Unit\Invoices\Domain\ValueObjects;

use Modules\Invoices\Domain\Exceptions\InvalidInvoiceData;
use Modules\Invoices\Domain\ValueObjects\Quantity;
use Modules\Invoices\Domain\ValueObjects\UnitPrice;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class UnitPriceTest extends TestCase
{
    public function testAcceptsBounds(): void
    {
        self::assertSame(1, new UnitPrice(1)->value);
        self::assertSame(2_147_483_647, new UnitPrice(UnitPrice::MAX)->value);
    }

    #[DataProvider('outOfRange')]
    public function testRejectsOutOfRange(int $value): void
    {
        $this->expectException(InvalidInvoiceData::class);

        new UnitPrice($value);
    }

    /** @return iterable<string, array{int}> */
    public static function outOfRange(): iterable
    {
        yield 'zero' => [0];
        yield 'negative' => [-1];
        yield 'above the column range' => [UnitPrice::MAX + 1];
    }

    public function testTimesQuantity(): void
    {
        self::assertSame(3000, new UnitPrice(1500)->times(new Quantity(2))->amount);
    }

    public function testTimesMaximalValuesFitsInMoney(): void
    {
        $total = new UnitPrice(UnitPrice::MAX)->times(new Quantity(Quantity::MAX));

        self::assertSame(4_611_686_014_132_420_609, $total->amount);
    }
}
