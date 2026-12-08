<?php

declare(strict_types=1);

namespace Modules\Invoices\Application\Actions;

use Illuminate\Database\ConnectionInterface;
use Modules\Invoices\Application\Jobs\NotifyCustomer;
use Modules\Invoices\Domain\Exceptions\InvalidStatusTransition;
use Modules\Invoices\Domain\Exceptions\InvoiceCannotBeSent;
use Modules\Invoices\Domain\Exceptions\InvoiceNotFound;
use Modules\Invoices\Domain\Invoice;
use Modules\Invoices\Domain\InvoiceRepository;
use Modules\Invoices\Domain\ValueObjects\InvoiceId;
use Shared\Outbox\Outbox;

/**
 * Moves a draft to `sending` and records the customer notification in the outbox, in one
 * transaction: both commit or neither does, and nothing in it talks to the network. The row
 * lock makes a concurrent send wait and then fail on the status, so one send queues one
 * notification. The relay publishes the notification after the commit.
 */
final readonly class SendInvoiceAction
{
    public function __construct(
        private ConnectionInterface $db,
        private InvoiceRepository $invoices,
        private Outbox $outbox,
    ) {}

    /**
     * @throws InvoiceNotFound
     * @throws InvalidStatusTransition the invoice is not a draft
     * @throws InvoiceCannotBeSent the invoice has no product lines
     */
    public function __invoke(InvoiceId $id): Invoice
    {
        return $this->db->transaction(function () use ($id): Invoice {
            $invoice = $this->invoices->getForUpdate($id);
            $invoice->send();
            $this->invoices->save($invoice);
            $this->outbox->add(new NotifyCustomer($id->value));

            return $invoice;
        });
    }
}
