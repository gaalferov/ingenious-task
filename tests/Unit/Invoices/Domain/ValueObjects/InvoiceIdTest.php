<?php

declare(strict_types=1);

namespace Tests\Unit\Invoices\Domain\ValueObjects;

use Modules\Invoices\Domain\Exceptions\InvalidInvoiceData;
use Modules\Invoices\Domain\ValueObjects\InvoiceId;
use PHPUnit\Framework\TestCase;

final class InvoiceIdTest extends TestCase
{
    public function testKeepsValidUuidInLowerCase(): void
    {
        $id = InvoiceId::fromString('0193B5C2-7C1A-7000-8000-00000000000A');

        self::assertSame('0193b5c2-7c1a-7000-8000-00000000000a', $id->value);
    }

    public function testRejectsInvalidValue(): void
    {
        $this->expectException(InvalidInvoiceData::class);

        InvoiceId::fromString('not-a-uuid');
    }
}
