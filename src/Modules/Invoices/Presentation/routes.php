<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Route;
use Modules\Invoices\Presentation\Http\InvoiceController;
use Modules\Invoices\Presentation\Http\SendInvoiceController;

// Loaded by the Invoices service provider. The parameter is named `invoice` on purpose:
// Notifications registers global patterns for `reference` and `action`.
Route::middleware('api')->prefix('api')->group(static function (): void {
    Route::apiResource('invoices', InvoiceController::class)
        ->only(['store', 'show'])
        ->whereUuid('invoice')
        ->middlewareFor('store', 'idempotent');

    Route::post('invoices/{invoice}/send', SendInvoiceController::class)
        ->whereUuid('invoice')
        ->middleware('idempotent')
        ->name('invoices.send');
});
