<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Route;
use Modules\Invoices\Presentation\Http\CreateInvoiceController;
use Modules\Invoices\Presentation\Http\SendInvoiceController;
use Modules\Invoices\Presentation\Http\ShowInvoiceController;

// Loaded by the Invoices service provider. The parameter is named `invoice` on purpose:
// Notifications registers global patterns for `reference` and `action`.
Route::middleware('api')->prefix('api')->group(static function (): void {
    Route::post('invoices', CreateInvoiceController::class)
        ->middleware('idempotent')
        ->name('invoices.store');

    Route::get('invoices/{invoice}', ShowInvoiceController::class)
        ->whereUuid('invoice')
        ->name('invoices.show');

    Route::post('invoices/{invoice}/send', SendInvoiceController::class)
        ->whereUuid('invoice')
        ->middleware('idempotent')
        ->name('invoices.send');
});
