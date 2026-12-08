<?php

declare(strict_types=1);

namespace Modules\Invoices\Presentation\Http;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Modules\Invoices\Domain\Invoice;
use Modules\Invoices\Domain\ProductLine;

/**
 * The invoice in the format of the task: lines with their totals and the total price.
 *
 * @property-read Invoice $resource
 */
final class InvoiceResource extends JsonResource
{
    public function __construct(
        private readonly Invoice $invoice,
    ) {
        parent::__construct($invoice);
    }

    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->invoice->id()->value,
            'status' => $this->invoice->status()->value,
            'customer_name' => $this->invoice->customer()->name->value,
            'customer_email' => $this->invoice->customer()->email->value,
            /** @var list<array{product_name: string, quantity: int, unit_price: int, total_unit_price: int}> */
            'product_lines' => array_map(
                static fn (ProductLine $line): array => [
                    'product_name' => $line->productName->value,
                    'quantity' => $line->quantity->value,
                    'unit_price' => $line->unitPrice->value,
                    'total_unit_price' => $line->totalUnitPrice()->amount,
                ],
                $this->invoice->productLines(),
            ),
            'total_price' => $this->invoice->totalPrice()->amount,
        ];
    }
}
