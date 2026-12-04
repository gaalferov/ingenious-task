<?php

declare(strict_types=1);

namespace Modules\Invoices\Presentation\Http;

use Illuminate\Foundation\Http\FormRequest;
use Modules\Invoices\Application\Data\CreateInvoiceData;
use Modules\Invoices\Application\Data\ProductLineData;
use Modules\Invoices\Domain\ValueObjects\Email;
use Modules\Invoices\Domain\ValueObjects\Name;
use Modules\Invoices\Domain\ValueObjects\Quantity;
use Modules\Invoices\Domain\ValueObjects\UnitPrice;

/**
 * Field-level validation at the HTTP edge; the value objects enforce the same rules again
 * in the domain. The limits come from the value objects, so each number lives once.
 */
final class CreateInvoiceRequest extends FormRequest
{
    /**
     * Only a JSON body counts: Laravel would otherwise merge query string fields into the
     * input, and the Idempotency-Key fingerprint covers the body. Without a JSON content type
     * the body is ignored, because TrimStrings and ConvertEmptyStringsToNull clean the JSON
     * data only for JSON requests.
     *
     * @return array<array-key, mixed>
     */
    public function validationData(): array
    {
        return $this->isJson() ? $this->json()->all() : [];
    }

    /** @return array<string, list<string>> */
    public function rules(): array
    {
        return [
            'customer_name' => ['required', 'string', 'max:'.Name::MAX_LENGTH, 'not_regex:/\p{Cc}/u'],
            'customer_email' => ['required', 'string', 'max:'.Email::MAX_LENGTH, 'email:filter'],
            'product_lines' => ['sometimes', 'array', 'list'],
            'product_lines.*.product_name' => ['required', 'string', 'max:'.Name::MAX_LENGTH, 'not_regex:/\p{Cc}/u'],
            'product_lines.*.quantity' => ['required', 'integer:strict', 'min:1', 'max:'.Quantity::MAX],
            'product_lines.*.unit_price' => ['required', 'integer:strict', 'min:1', 'max:'.UnitPrice::MAX],
        ];
    }

    public function toData(): CreateInvoiceData
    {
        /** @var array{customer_name: string, customer_email: string, product_lines?: list<array{product_name: string, quantity: int, unit_price: int}>} $data */
        $data = $this->validated();

        return new CreateInvoiceData(
            $data['customer_name'],
            $data['customer_email'],
            array_map(
                static fn (array $line): ProductLineData => new ProductLineData(
                    $line['product_name'],
                    $line['quantity'],
                    $line['unit_price'],
                ),
                $data['product_lines'] ?? [],
            ),
        );
    }
}
