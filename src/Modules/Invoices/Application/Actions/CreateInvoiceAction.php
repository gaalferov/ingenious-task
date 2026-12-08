<?php

declare(strict_types=1);

namespace Modules\Invoices\Application\Actions;

use Modules\Invoices\Application\Data\CreateInvoiceData;
use Modules\Invoices\Application\Data\ProductLineData;
use Modules\Invoices\Domain\Exceptions\InvalidInvoiceData;
use Modules\Invoices\Domain\Invoice;
use Modules\Invoices\Domain\InvoiceRepository;
use Modules\Invoices\Domain\ProductLine;
use Modules\Invoices\Domain\ValueObjects\Customer;
use Modules\Invoices\Domain\ValueObjects\Email;
use Modules\Invoices\Domain\ValueObjects\Name;
use Modules\Invoices\Domain\ValueObjects\Quantity;
use Modules\Invoices\Domain\ValueObjects\UnitPrice;

final readonly class CreateInvoiceAction
{
    public function __construct(
        private InvoiceRepository $invoices,
    ) {}

    /** @throws InvalidInvoiceData a value breaks a domain rule the request cannot check, e.g. the total is too large */
    public function __invoke(CreateInvoiceData $data): Invoice
    {
        $invoice = Invoice::draft(
            $this->invoices->nextIdentity(),
            new Customer(new Name($data->customerName), new Email($data->customerEmail)),
            array_map(
                static fn (ProductLineData $line): ProductLine => new ProductLine(
                    new Name($line->productName),
                    new Quantity($line->quantity),
                    new UnitPrice($line->unitPrice),
                ),
                $data->productLines,
            ),
        );

        $this->invoices->add($invoice);

        return $invoice;
    }
}
