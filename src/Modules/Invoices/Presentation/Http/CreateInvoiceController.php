<?php

declare(strict_types=1);

namespace Modules\Invoices\Presentation\Http;

use Illuminate\Http\JsonResponse;
use Modules\Invoices\Application\CreateInvoice;
use Symfony\Component\HttpFoundation\Response;

final readonly class CreateInvoiceController
{
    public function __invoke(CreateInvoiceRequest $request, CreateInvoice $createInvoice): JsonResponse
    {
        $invoice = $createInvoice->handle($request->toData());

        return new InvoiceResource($invoice)
            ->response()
            ->setStatusCode(Response::HTTP_CREATED)
            ->header('Location', route('invoices.show', ['invoiceId' => $invoice->id()->value]));
    }
}
