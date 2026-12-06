<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Route;
use Modules\Invoices\Presentation\Http\CreateInvoiceController;
use Modules\Invoices\Presentation\Http\SendInvoiceController;
use Modules\Invoices\Presentation\Http\ShowInvoiceController;

// Loaded by the Invoices service provider, which also binds `{invoiceId}` to an InvoiceId
// (route bindings are global by parameter name, so the name is specific to this module).
Route::middleware('api')->prefix('api')->group(static function (): void {
    Route::post('invoices', CreateInvoiceController::class)
        ->middleware('idempotent')
        ->name('invoices.store');

    Route::get('invoices/{invoiceId}', ShowInvoiceController::class)
        ->whereUuid('invoiceId')
        ->name('invoices.show');

    Route::post('invoices/{invoiceId}/send', SendInvoiceController::class)
        ->whereUuid('invoiceId')
        ->middleware('idempotent')
        ->name('invoices.send');
});
