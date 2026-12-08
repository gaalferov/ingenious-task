<?php

declare(strict_types=1);

namespace Modules\Invoices\Presentation\Http;

use Illuminate\Http\JsonResponse;
use Modules\Invoices\Application\Actions\SendInvoiceAction;
use Modules\Invoices\Domain\Exceptions\InvalidStatusTransition;
use Modules\Invoices\Domain\Exceptions\InvoiceCannotBeSent;
use Modules\Invoices\Domain\Exceptions\InvoiceNotFound;
use Modules\Invoices\Domain\ValueObjects\InvoiceId;
use Symfony\Component\HttpFoundation\Response;

final readonly class SendInvoiceController
{
    /**
     * Send an invoice.
     *
     * 202: the invoice is `sending` and its notification is recorded; the email goes out asynchronously.
     *
     * @throws InvoiceNotFound
     * @throws InvalidStatusTransition
     * @throws InvoiceCannotBeSent
     */
    public function __invoke(InvoiceId $invoiceId, SendInvoiceAction $sendInvoiceAction): JsonResponse
    {
        return new InvoiceResource($sendInvoiceAction($invoiceId))
            ->response()
            ->setStatusCode(Response::HTTP_ACCEPTED);
    }
}
