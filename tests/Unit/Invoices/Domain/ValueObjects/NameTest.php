<?php

declare(strict_types=1);

namespace Tests\Unit\Invoices\Domain\ValueObjects;

use Modules\Invoices\Domain\Exceptions\InvalidInvoiceData;
use Modules\Invoices\Domain\ValueObjects\Name;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class NameTest extends TestCase
{
    public function testKeepsTheValue(): void
    {
        self::assertSame('Jane Doe', new Name('Jane Doe')->value);
    }

    public function testAcceptsNameOf255MultibyteCharacters(): void
    {
        $name = str_repeat('ж', 255);

        self::assertSame($name, new Name($name)->value);
    }

    #[DataProvider('invalidNames')]
    public function testRejectsInvalidName(string $name): void
    {
        $this->expectException(InvalidInvoiceData::class);
        $this->expectExceptionMessage('A name must be 1 to 255 characters, not blank and without control characters.');

        new Name($name);
    }

    /** @return iterable<string, array{string}> */
    public static function invalidNames(): iterable
    {
        yield 'empty' => [''];
        yield 'whitespace only' => ['   '];
        yield 'no-break spaces only' => ["\u{00A0}\u{00A0}"];
        yield 'zero-width space only' => ["\u{200B}"];
        yield '256 multibyte characters' => [str_repeat('ж', 256)];
        yield 'contains a NUL byte' => ["Jane\0Doe"];
        yield 'contains a control character' => ["Jane\x07Doe"];
        yield 'invalid UTF-8' => ["Jane\xC3\x28Doe"];
    }
}
