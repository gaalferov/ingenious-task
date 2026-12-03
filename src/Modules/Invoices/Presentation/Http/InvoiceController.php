<?php

declare(strict_types=1);

namespace Modules\Invoices\Presentation\Http;

use Illuminate\Http\JsonResponse;
use Modules\Invoices\Application\CreateInvoice;
use Modules\Invoices\Domain\InvoiceRepository;
use Modules\Invoices\Domain\ValueObjects\InvoiceId;
use Symfony\Component\HttpFoundation\Response;

final readonly class InvoiceController
{
    public function store(CreateInvoiceRequest $request, CreateInvoice $createInvoice): JsonResponse
    {
        $invoice = $createInvoice->handle($request->toData());

        return new InvoiceResource($invoice)
            ->response()
            ->setStatusCode(Response::HTTP_CREATED)
            ->header('Location', route('invoices.show', ['invoice' => $invoice->id()->value]));
    }

    /** The route accepts only a UUID, so InvoiceId::fromString() cannot fail here. */
    public function show(string $invoice, InvoiceRepository $invoices): InvoiceResource
    {
        return new InvoiceResource($invoices->get(InvoiceId::fromString($invoice)));
    }
}
