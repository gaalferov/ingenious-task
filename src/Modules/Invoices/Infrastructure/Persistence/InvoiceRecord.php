<?php

declare(strict_types=1);

namespace Modules\Invoices\Infrastructure\Persistence;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Modules\Invoices\Domain\Enums\InvoiceStatus;

/** Persistence record of an invoice; the domain works with the Invoice aggregate. */
final class InvoiceRecord extends Model
{
    use HasUuids;

    protected $table = 'invoices';

    protected $fillable = [
        'id',
        'customer_name',
        'customer_email',
        'status',
    ];

    /** @return HasMany<ProductLineRecord, $this> */
    public function lines(): HasMany
    {
        return $this->hasMany(ProductLineRecord::class, 'invoice_id')->orderBy('position');
    }

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'status' => InvoiceStatus::class,
        ];
    }
}
