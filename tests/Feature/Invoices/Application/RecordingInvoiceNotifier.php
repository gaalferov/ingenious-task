<?php

declare(strict_types=1);

namespace Tests\Feature\Invoices\Application;

use Modules\Invoices\Application\Ports\InvoiceNotifier;
use Modules\Invoices\Domain\Invoice;

final class RecordingInvoiceNotifier implements InvoiceNotifier
{
    /** @var list<string> */
    public array $notified = [];

    public function notifyCustomer(Invoice $invoice): void
    {
        $this->notified[] = $invoice->id()->value;
    }
}
