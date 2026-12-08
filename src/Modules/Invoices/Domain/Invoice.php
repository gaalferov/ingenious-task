<?php

declare(strict_types=1);

namespace Modules\Invoices\Domain;

use Modules\Invoices\Domain\Enums\InvoiceStatus;
use Modules\Invoices\Domain\Exceptions\InvalidStatusTransition;
use Modules\Invoices\Domain\Exceptions\InvoiceCannotBeSent;
use Modules\Invoices\Domain\ValueObjects\Customer;
use Modules\Invoices\Domain\ValueObjects\InvoiceId;
use Modules\Invoices\Domain\ValueObjects\Money;

/**
 * Aggregate root. The product lines are value objects inside it, and every status change
 * goes through it, so a transition that `InvoiceStatus` does not allow never happens.
 */
final class Invoice
{
    private readonly Money $totalPrice;

    /** @param list<ProductLine> $productLines */
    private function __construct(
        private readonly InvoiceId $id,
        private readonly Customer $customer,
        private InvoiceStatus $status,
        private readonly array $productLines,
    ) {
        $this->totalPrice = array_reduce(
            $productLines,
            static fn (Money $total, ProductLine $line): Money => $total->add($line->totalUnitPrice()),
            Money::zero(),
        );
    }

    /** @param list<ProductLine> $productLines */
    public static function draft(InvoiceId $id, Customer $customer, array $productLines): self
    {
        return new self($id, $customer, InvoiceStatus::Draft, $productLines);
    }

    /** @param list<ProductLine> $productLines */
    public static function reconstitute(InvoiceId $id, Customer $customer, InvoiceStatus $status, array $productLines): self
    {
        return new self($id, $customer, $status, $productLines);
    }

    public function id(): InvoiceId
    {
        return $this->id;
    }

    public function customer(): Customer
    {
        return $this->customer;
    }

    public function status(): InvoiceStatus
    {
        return $this->status;
    }

    /** @return list<ProductLine> */
    public function productLines(): array
    {
        return $this->productLines;
    }

    public function totalPrice(): Money
    {
        return $this->totalPrice;
    }

    public function send(): void
    {
        $this->ensureCanMoveTo(InvoiceStatus::Sending);

        if ($this->productLines === []) {
            throw InvoiceCannotBeSent::withoutProductLines();
        }

        $this->status = InvoiceStatus::Sending;
    }

    public function markSentToClient(): void
    {
        $this->ensureCanMoveTo(InvoiceStatus::SentToClient);

        $this->status = InvoiceStatus::SentToClient;
    }

    private function ensureCanMoveTo(InvoiceStatus $target): void
    {
        if (! $this->status->canTransitionTo($target)) {
            throw InvalidStatusTransition::from($this->status, $target);
        }
    }
}
