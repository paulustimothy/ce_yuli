<?php

use App\Http\Controllers\PdfPrintController;
use Illuminate\Support\Facades\Route;

Route::redirect('/', '/admin');

Route::middleware('auth')->prefix('admin/print')->name('print.')->group(function (): void {
    Route::get('/test-invoice', [PdfPrintController::class, 'testInvoice'])->name('test-invoice');
    Route::get('/invoice/{invoice}', [PdfPrintController::class, 'invoice'])->name('invoice');
    Route::get('/quotation/{quotation}', [PdfPrintController::class, 'quotation'])->name('quotation');
    Route::get('/delivery-note/{deliveryNote}', [PdfPrintController::class, 'deliveryNote'])->name('delivery-note');
    Route::get('/receipt', [PdfPrintController::class, 'receipt'])->name('receipt');
});
