<?php

declare(strict_types=1);

namespace Modules\Invoices\Domain\ValueObjects;

use Modules\Invoices\Domain\Exceptions\InvalidInvoiceData;

/** A short human-readable text: the name of a customer or of a product. */
final readonly class Name
{
    public const int MAX_LENGTH = 255;

    public function __construct(
        public string $value,
    ) {
        if (self::isBlank($value) || self::hasControlCharacter($value) || mb_strlen($value) > self::MAX_LENGTH) {
            throw InvalidInvoiceData::invalidName();
        }
    }

    /** Nothing but whitespace, separators or invisible format characters (a no-break or zero-width space). */
    private static function isBlank(string $value): bool
    {
        return preg_match('/\A[\s\p{Z}\p{Cf}]*\z/u', $value) === 1;
    }

    /** Also true for invalid UTF-8. A NUL byte would be cut off by the database driver. */
    private static function hasControlCharacter(string $value): bool
    {
        return preg_match('/\p{Cc}/u', $value) !== 0;
    }
}
