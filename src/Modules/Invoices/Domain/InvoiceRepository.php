<?php

declare(strict_types=1);

namespace Modules\Invoices\Domain;

use Modules\Invoices\Domain\Exceptions\InvoiceNotFound;
use Modules\Invoices\Domain\ValueObjects\InvoiceId;

interface InvoiceRepository
{
    public function nextIdentity(): InvoiceId;

    /** Stores a new invoice with its product lines in one transaction. */
    public function add(Invoice $invoice): void;

    /** @throws InvoiceNotFound */
    public function get(InvoiceId $id): Invoice;
}
