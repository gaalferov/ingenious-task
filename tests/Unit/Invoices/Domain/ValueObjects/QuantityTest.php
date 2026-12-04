<?php

declare(strict_types=1);

namespace Tests\Unit\Invoices\Domain\ValueObjects;

use Modules\Invoices\Domain\Exceptions\InvalidInvoiceData;
use Modules\Invoices\Domain\ValueObjects\Quantity;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class QuantityTest extends TestCase
{
    public function testAcceptsBounds(): void
    {
        self::assertSame(1, new Quantity(1)->value);
        self::assertSame(2_147_483_647, new Quantity(Quantity::MAX)->value);
    }

    #[DataProvider('outOfRange')]
    public function testRejectsOutOfRange(int $value): void
    {
        $this->expectException(InvalidInvoiceData::class);

        new Quantity($value);
    }

    /** @return iterable<string, array{int}> */
    public static function outOfRange(): iterable
    {
        yield 'zero' => [0];
        yield 'negative' => [-1];
        yield 'above the column range' => [Quantity::MAX + 1];
    }
}
