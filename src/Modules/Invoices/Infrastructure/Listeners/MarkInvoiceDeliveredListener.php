<?php

declare(strict_types=1);

namespace Modules\Invoices\Infrastructure\Listeners;

use Illuminate\Support\Facades\Log;
use Modules\Invoices\Application\Actions\MarkInvoiceSentToClientAction;
use Modules\Invoices\Domain\Exceptions\InvoiceNotFound;
use Modules\Invoices\Domain\ValueObjects\InvoiceId;
use Modules\Notifications\Api\Events\WebhookDeliveredEvent;

/**
 * Adapter from the Notifications module's delivery event to the Invoices use case. Runs
 * synchronously inside the webhook request: a database error fails the webhook, so the
 * provider retries it. Other modules may send notifications too, so an id that is not an
 * invoice is normal and ignored.
 */
final readonly class MarkInvoiceDeliveredListener
{
    public function __construct(
        private MarkInvoiceSentToClientAction $markSentToClientAction,
    ) {}

    public function handle(WebhookDeliveredEvent $event): void
    {
        $id = $event->resourceId->toString();

        try {
            ($this->markSentToClientAction)(InvoiceId::fromString($id));
        } catch (InvoiceNotFound) {
            Log::debug('Delivery reported for a resource that is not an invoice.', ['resource_id' => $id]);
        }
    }
}
