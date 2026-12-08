<?php

declare(strict_types=1);

namespace Modules\Invoices\Application\Ports;

use Modules\Invoices\Domain\Invoice;

/** Tells the customer about their invoice. Implemented in Infrastructure over the Notifications module. */
interface InvoiceNotifier
{
    public function notifyCustomer(Invoice $invoice): void;
}
