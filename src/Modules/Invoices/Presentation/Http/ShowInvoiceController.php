<?php

declare(strict_types=1);

namespace Modules\Invoices\Presentation\Http;

use Modules\Invoices\Domain\InvoiceRepository;
use Modules\Invoices\Domain\ValueObjects\InvoiceId;

final readonly class ShowInvoiceController
{
    /** The route accepts only a UUID, so InvoiceId::fromString() cannot fail here. */
    public function __invoke(string $invoice, InvoiceRepository $invoices): InvoiceResource
    {
        return new InvoiceResource($invoices->get(InvoiceId::fromString($invoice)));
    }
}
