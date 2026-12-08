<?php

declare(strict_types=1);

namespace Modules\Invoices\Infrastructure\Persistence;

use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Str;
use Modules\Invoices\Domain\Exceptions\InvoiceNotFound;
use Modules\Invoices\Domain\Invoice;
use Modules\Invoices\Domain\InvoiceRepository;
use Modules\Invoices\Domain\ProductLine;
use Modules\Invoices\Domain\ValueObjects\Customer;
use Modules\Invoices\Domain\ValueObjects\Email;
use Modules\Invoices\Domain\ValueObjects\InvoiceId;
use Modules\Invoices\Domain\ValueObjects\Name;
use Modules\Invoices\Domain\ValueObjects\Quantity;
use Modules\Invoices\Domain\ValueObjects\UnitPrice;

final readonly class EloquentInvoiceRepository implements InvoiceRepository
{
    public function __construct(
        private ConnectionInterface $db,
    ) {}

    public function nextIdentity(): InvoiceId
    {
        return InvoiceId::fromString(Str::uuid7()->toString());
    }

    public function add(Invoice $invoice): void
    {
        $this->db->transaction(static function () use ($invoice): void {
            $record = InvoiceRecord::query()->create([
                'id' => $invoice->id()->value,
                'customer_name' => $invoice->customer()->name->value,
                'customer_email' => $invoice->customer()->email->value,
                'status' => $invoice->status(),
            ]);

            foreach ($invoice->productLines() as $position => $line) {
                $record->lines()->create([
                    'name' => $line->productName->value,
                    'quantity' => $line->quantity->value,
                    'unit_price' => $line->unitPrice->value,
                    'position' => $position,
                ]);
            }
        });
    }

    public function get(InvoiceId $id): Invoice
    {
        return $this->toInvoice($id, InvoiceRecord::query()->with('lines')->find($id->value));
    }

    public function getForUpdate(InvoiceId $id): Invoice
    {
        return $this->toInvoice($id, InvoiceRecord::query()->with('lines')->lockForUpdate()->find($id->value));
    }

    public function save(Invoice $invoice): void
    {
        InvoiceRecord::query()
            ->whereKey($invoice->id()->value)
            ->update(['status' => $invoice->status()]);
    }

    private function toInvoice(InvoiceId $id, ?InvoiceRecord $record): Invoice
    {
        if ($record === null) {
            throw InvoiceNotFound::withId($id);
        }

        return Invoice::reconstitute(
            InvoiceId::fromString($record->id),
            new Customer(new Name($record->customer_name), new Email($record->customer_email)),
            $record->status,
            array_values(array_map(
                static fn (ProductLineRecord $line): ProductLine => new ProductLine(
                    new Name($line->name),
                    new Quantity($line->quantity),
                    new UnitPrice($line->unit_price),
                ),
                $record->lines->all(),
            )),
        );
    }
}
