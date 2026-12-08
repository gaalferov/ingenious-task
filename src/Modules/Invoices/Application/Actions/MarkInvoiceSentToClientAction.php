<?php

declare(strict_types=1);

namespace Modules\Invoices\Application\Actions;

use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Facades\Log;
use Modules\Invoices\Domain\Enums\InvoiceStatus;
use Modules\Invoices\Domain\Exceptions\InvoiceNotFound;
use Modules\Invoices\Domain\InvoiceRepository;
use Modules\Invoices\Domain\ValueObjects\InvoiceId;

/**
 * Records that the customer received the invoice. A provider repeats webhooks, and the mock
 * one can be called for any invoice, so only `sending` moves on: a repeat for a delivered
 * invoice changes nothing, and a report for a draft is logged and ignored rather than failed
 * (an error answer would make a real provider retry forever).
 */
final readonly class MarkInvoiceSentToClientAction
{
    public function __construct(
        private ConnectionInterface $db,
        private InvoiceRepository $invoices,
    ) {}

    /** @throws InvoiceNotFound */
    public function __invoke(InvoiceId $id): void
    {
        $this->db->transaction(function () use ($id): void {
            $invoice = $this->invoices->getForUpdate($id);

            if ($invoice->status() === InvoiceStatus::SentToClient) {
                return;
            }

            if ($invoice->status() !== InvoiceStatus::Sending) {
                Log::warning('Delivery reported for an invoice that was not sent.', [
                    'invoice_id' => $id->value,
                    'status' => $invoice->status()->value,
                ]);

                return;
            }

            $invoice->markSentToClient();
            $this->invoices->save($invoice);
        });
    }
}
