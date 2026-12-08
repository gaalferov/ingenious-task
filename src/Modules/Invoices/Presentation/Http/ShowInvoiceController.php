<?php

declare(strict_types=1);

namespace Modules\Invoices\Presentation\Http;

use Modules\Invoices\Domain\InvoiceRepository;
use Modules\Invoices\Domain\ValueObjects\InvoiceId;

final readonly class ShowInvoiceController
{
    /** Show an invoice in the format of the task. */
    public function __invoke(InvoiceId $invoiceId, InvoiceRepository $invoices): InvoiceResource
    {
        return new InvoiceResource($invoices->get($invoiceId));
    }
}
