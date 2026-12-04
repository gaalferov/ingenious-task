<?php

declare(strict_types=1);

namespace Tests\Unit\Invoices\Domain;

use Modules\Invoices\Domain\ProductLine;
use Modules\Invoices\Domain\ValueObjects\Name;
use Modules\Invoices\Domain\ValueObjects\Quantity;
use Modules\Invoices\Domain\ValueObjects\UnitPrice;
use PHPUnit\Framework\TestCase;

final class ProductLineTest extends TestCase
{
    public function testTotalUnitPrice(): void
    {
        $line = new ProductLine(new Name('Hosting'), new Quantity(2), new UnitPrice(1500));

        self::assertSame(3000, $line->totalUnitPrice()->amount);
    }
}
