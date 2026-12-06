<?php

declare(strict_types=1);

namespace Tests\Unit\Invoices\Domain\ValueObjects;

use Modules\Invoices\Domain\Exceptions\InvalidInvoiceData;
use Modules\Invoices\Domain\ValueObjects\Email;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class EmailTest extends TestCase
{
    public function testAcceptsValidAddress(): void
    {
        self::assertSame('jane@example.com', new Email('jane@example.com')->value);
    }

    #[DataProvider('invalidAddresses')]
    public function testRejectsInvalid(string $value): void
    {
        $this->expectException(InvalidInvoiceData::class);

        new Email($value);
    }

    /** @return iterable<string, array{string}> */
    public static function invalidAddresses(): iterable
    {
        yield 'empty' => [''];
        yield 'no at sign' => ['not-an-email'];
        yield 'no domain' => ['jane@'];
        yield 'longer than 255 characters' => [str_repeat('a', 64).'@'.str_repeat('b', 187).'.com'];
    }
}
