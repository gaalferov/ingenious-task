<?php

declare(strict_types=1);

namespace Tests\Unit\Invoices\Domain;

use Modules\Invoices\Domain\Enums\InvoiceStatus;
use Modules\Invoices\Domain\Exceptions\InvalidInvoiceData;
use Modules\Invoices\Domain\Exceptions\InvalidStatusTransition;
use Modules\Invoices\Domain\Exceptions\InvoiceCannotBeSent;
use Modules\Invoices\Domain\Invoice;
use Modules\Invoices\Domain\ProductLine;
use Modules\Invoices\Domain\ValueObjects\Customer;
use Modules\Invoices\Domain\ValueObjects\Email;
use Modules\Invoices\Domain\ValueObjects\InvoiceId;
use Modules\Invoices\Domain\ValueObjects\Name;
use Modules\Invoices\Domain\ValueObjects\Quantity;
use Modules\Invoices\Domain\ValueObjects\UnitPrice;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class InvoiceTest extends TestCase
{
    public function testDraftStartsInDraftWithLinesInOrderAndTotal(): void
    {
        $invoice = Invoice::draft($this->id(), $this->customer(), [
            $this->line('Hosting', 2, 1500),
            $this->line('Domain', 1, 500),
        ]);

        self::assertSame(InvoiceStatus::Draft, $invoice->status());
        self::assertSame(['Hosting', 'Domain'], $this->productNames($invoice));
        self::assertSame(3500, $invoice->totalPrice()->amount);
    }

    public function testDraftWithoutProductLinesHasZeroTotal(): void
    {
        $invoice = Invoice::draft($this->id(), $this->customer(), []);

        self::assertSame([], $invoice->productLines());
        self::assertSame(0, $invoice->totalPrice()->amount);
    }

    public function testDraftRejectsTotalThatOverflows(): void
    {
        $this->expectException(InvalidInvoiceData::class);

        Invoice::draft($this->id(), $this->customer(), [
            $this->line('A', Quantity::MAX, UnitPrice::MAX),
            $this->line('B', Quantity::MAX, UnitPrice::MAX),
            $this->line('C', Quantity::MAX, UnitPrice::MAX),
        ]);
    }

    public function testSendMovesDraftWithLinesToSending(): void
    {
        $invoice = Invoice::draft($this->id(), $this->customer(), [$this->line('Hosting', 1, 100)]);

        $invoice->send();

        self::assertSame(InvoiceStatus::Sending, $invoice->status());
    }

    public function testSendRequiresProductLines(): void
    {
        $invoice = Invoice::draft($this->id(), $this->customer(), []);

        try {
            $invoice->send();
            self::fail('An invoice without product lines was sent.');
        } catch (InvoiceCannotBeSent) {
            self::assertSame(InvoiceStatus::Draft, $invoice->status());
        }
    }

    #[DataProvider('statusesOtherThanDraft')]
    public function testSendFromAnotherStatusIsRejected(InvoiceStatus $status): void
    {
        $invoice = Invoice::reconstitute($this->id(), $this->customer(), $status, [$this->line('Hosting', 1, 100)]);

        $this->expectException(InvalidStatusTransition::class);

        $invoice->send();
    }

    /** @return iterable<string, array{InvoiceStatus}> */
    public static function statusesOtherThanDraft(): iterable
    {
        yield 'sending' => [InvoiceStatus::Sending];
        yield 'sent-to-client' => [InvoiceStatus::SentToClient];
    }

    public function testMarkSentToClientMovesSendingToSentToClient(): void
    {
        $invoice = Invoice::reconstitute($this->id(), $this->customer(), InvoiceStatus::Sending, [$this->line('Hosting', 1, 100)]);

        $invoice->markSentToClient();

        self::assertSame(InvoiceStatus::SentToClient, $invoice->status());
    }

    #[DataProvider('statusesOtherThanSending')]
    public function testMarkSentToClientFromAnotherStatusIsRejected(InvoiceStatus $status): void
    {
        $invoice = Invoice::reconstitute($this->id(), $this->customer(), $status, [$this->line('Hosting', 1, 100)]);

        $this->expectException(InvalidStatusTransition::class);

        $invoice->markSentToClient();
    }

    /** @return iterable<string, array{InvoiceStatus}> */
    public static function statusesOtherThanSending(): iterable
    {
        yield 'draft' => [InvoiceStatus::Draft];
        yield 'sent-to-client' => [InvoiceStatus::SentToClient];
    }

    public function testReconstituteKeepsStatusAndTotal(): void
    {
        $id = $this->id();

        $invoice = Invoice::reconstitute($id, $this->customer(), InvoiceStatus::SentToClient, [
            $this->line('Hosting', 3, 100),
        ]);

        self::assertSame($id, $invoice->id());
        self::assertSame(InvoiceStatus::SentToClient, $invoice->status());
        self::assertSame('Jane Doe', $invoice->customer()->name->value);
        self::assertSame(300, $invoice->totalPrice()->amount);
    }

    private function id(): InvoiceId
    {
        return InvoiceId::fromString('0193b5c2-7c1a-7000-8000-00000000000a');
    }

    private function customer(): Customer
    {
        return new Customer(new Name('Jane Doe'), new Email('jane@example.com'));
    }

    private function line(string $name, int $quantity, int $unitPrice): ProductLine
    {
        return new ProductLine(new Name($name), new Quantity($quantity), new UnitPrice($unitPrice));
    }

    /** @return list<string> */
    private function productNames(Invoice $invoice): array
    {
        return array_map(static fn (ProductLine $line): string => $line->productName->value, $invoice->productLines());
    }
}
