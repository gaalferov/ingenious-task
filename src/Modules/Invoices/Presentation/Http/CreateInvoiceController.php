<?php

declare(strict_types=1);

namespace Modules\Invoices\Presentation\Http;

use Illuminate\Http\JsonResponse;
use Modules\Invoices\Application\Actions\CreateInvoiceAction;
use Symfony\Component\HttpFoundation\Response;

final readonly class CreateInvoiceController
{
    /**
     * Create a draft invoice.
     *
     * 201 with the invoice and a `Location` header.
     */
    public function __invoke(CreateInvoiceRequest $request, CreateInvoiceAction $createInvoiceAction): JsonResponse
    {
        $invoice = $createInvoiceAction($request->toData());

        return new InvoiceResource($invoice)
            ->response()
            ->setStatusCode(Response::HTTP_CREATED)
            ->header('Location', route('invoices.show', ['invoiceId' => $invoice->id()->value]));
    }
}
