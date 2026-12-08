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

    /**
     * Loads the invoice and locks its row until the surrounding transaction ends, so a
     * concurrent status change waits for this one. Call it inside a transaction.
     *
     * @throws InvoiceNotFound
     */
    public function getForUpdate(InvoiceId $id): Invoice;

    /**
     * Stores the status of an invoice that exists already; its lines never change. There is
     * no version check: load the invoice with getForUpdate() in the same transaction first.
     */
    public function save(Invoice $invoice): void;
}
