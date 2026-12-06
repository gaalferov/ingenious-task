<?php

declare(strict_types=1);

namespace Modules\Invoices\Presentation\Http;

use Illuminate\Http\JsonResponse;
use Modules\Invoices\Application\SendInvoice;
use Modules\Invoices\Domain\ValueObjects\InvoiceId;
use Symfony\Component\HttpFoundation\Response;

final readonly class SendInvoiceController
{
    /**
     * 202: the invoice is `sending` and its notification is recorded; the email goes out
     * asynchronously. The route accepts only a UUID, so InvoiceId::fromString() cannot fail.
     */
    public function __invoke(string $invoice, SendInvoice $sendInvoice): JsonResponse
    {
        return new InvoiceResource($sendInvoice->handle(InvoiceId::fromString($invoice)))
            ->response()
            ->setStatusCode(Response::HTTP_ACCEPTED);
    }
}
