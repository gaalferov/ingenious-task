<?php

declare(strict_types=1);

namespace Modules\Invoices\Infrastructure\Notifications;

use Modules\Invoices\Application\Ports\InvoiceNotifier;
use Modules\Invoices\Domain\Invoice;
use Modules\Notifications\Api\Data\NotifyData;
use Modules\Notifications\Api\NotificationFacadeInterface;
use Ramsey\Uuid\Uuid;

/**
 * Adapter to the Notifications module. The invoice id is the notification's reference, so
 * the delivery webhook names the invoice. The subject carries no customer input.
 */
final readonly class NotificationsInvoiceNotifier implements InvoiceNotifier
{
    public function __construct(
        private NotificationFacadeInterface $notifications,
    ) {}

    public function notifyCustomer(Invoice $invoice): void
    {
        $id = $invoice->id()->value;

        $this->notifications->notify(new NotifyData(
            resourceId: Uuid::fromString($id),
            toEmail: $invoice->customer()->email->value,
            subject: "Invoice {$id}",
            message: "Hello {$invoice->customer()->name->value},\n\n"
                ."your invoice {$id} is ready. Total: {$this->format($invoice->totalPrice()->amount)}.\n",
        ));
    }

    /** Minor units to "1234.56" with integer arithmetic only. */
    private function format(int $amount): string
    {
        return sprintf('%d.%02d', intdiv($amount, 100), $amount % 100);
    }
}
