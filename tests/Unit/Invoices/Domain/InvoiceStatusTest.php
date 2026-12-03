<?php

declare(strict_types=1);

namespace Tests\Unit\Invoices\Domain;

use Modules\Invoices\Domain\Enums\InvoiceStatus;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class InvoiceStatusTest extends TestCase
{
    #[DataProvider('transitions')]
    public function testCanTransitionTo(InvoiceStatus $from, InvoiceStatus $to, bool $allowed): void
    {
        self::assertSame($allowed, $from->canTransitionTo($to));
    }

    /** @return iterable<string, array{InvoiceStatus, InvoiceStatus, bool}> */
    public static function transitions(): iterable
    {
        yield 'draft to draft' => [InvoiceStatus::Draft, InvoiceStatus::Draft, false];
        yield 'draft to sending' => [InvoiceStatus::Draft, InvoiceStatus::Sending, true];
        yield 'draft to sent-to-client' => [InvoiceStatus::Draft, InvoiceStatus::SentToClient, false];
        yield 'sending to draft' => [InvoiceStatus::Sending, InvoiceStatus::Draft, false];
        yield 'sending to sending' => [InvoiceStatus::Sending, InvoiceStatus::Sending, false];
        yield 'sending to sent-to-client' => [InvoiceStatus::Sending, InvoiceStatus::SentToClient, true];
        yield 'sent-to-client to draft' => [InvoiceStatus::SentToClient, InvoiceStatus::Draft, false];
        yield 'sent-to-client to sending' => [InvoiceStatus::SentToClient, InvoiceStatus::Sending, false];
        yield 'sent-to-client to sent-to-client' => [InvoiceStatus::SentToClient, InvoiceStatus::SentToClient, false];
    }

    public function testValuesMatchTheTask(): void
    {
        self::assertSame(['draft', 'sending', 'sent-to-client'], array_column(InvoiceStatus::cases(), 'value'));
    }
}
