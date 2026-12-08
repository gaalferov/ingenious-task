<?php

declare(strict_types=1);

namespace Modules\Invoices\Application\Jobs;

use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\Attributes\Backoff;
use Illuminate\Queue\Attributes\Queue;
use Illuminate\Queue\Attributes\Timeout;
use Illuminate\Queue\Attributes\Tries;
use Illuminate\Support\Facades\Log;
use Modules\Invoices\Application\Ports\InvoiceNotifier;
use Modules\Invoices\Domain\Enums\InvoiceStatus;
use Modules\Invoices\Domain\Exceptions\InvoiceNotFound;
use Modules\Invoices\Domain\InvoiceRepository;
use Modules\Invoices\Domain\ValueObjects\InvoiceId;
use Throwable;

/**
 * Sends the invoice notification after `SendInvoiceAction` recorded it in the outbox. Carries only
 * the invoice id: the customer's data is read when the job runs, not copied into the queue.
 *
 * Retries: 8 attempts over about 11 hours (1 minute up to 5 hours apart). After the last one
 * the job goes to `failed_jobs` and `failed()` logs an error; the invoice stays `sending`
 * until someone runs `queue:retry --queue=invoices`. Delivery is at least once: a worker that
 * dies after the provider accepted the email sends it again on the retry.
 */
#[Queue('invoices')]
#[Tries(8)]
#[Backoff(60, 300, 900, 3600, 7200, 10800, 18000)]
#[Timeout(30)]
final class NotifyCustomer implements ShouldQueue
{
    use Queueable;

    public function __construct(
        public readonly string $invoiceId,
    ) {}

    public function handle(InvoiceRepository $invoices, InvoiceNotifier $notifier): void
    {
        try {
            $invoice = $invoices->get(InvoiceId::fromString($this->invoiceId));
        } catch (InvoiceNotFound) {
            Log::warning('Invoice notification skipped: the invoice does not exist.', ['invoice_id' => $this->invoiceId]);

            return;
        }

        // Delivery may have been confirmed already, or this is a repeated job.
        if ($invoice->status() !== InvoiceStatus::Sending) {
            return;
        }

        $notifier->notifyCustomer($invoice);
    }

    public function failed(Throwable $e): void
    {
        Log::error('Invoice notification failed after all retries.', [
            'invoice_id' => $this->invoiceId,
            'exception' => $e,
        ]);
    }
}
