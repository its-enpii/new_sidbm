<?php

declare(strict_types=1);

use App\Http\Controllers\Api\Control\ControlHealthController;
use App\Http\Controllers\Api\Control\ControlInvoiceController;
use App\Http\Controllers\Api\Control\ControlTenantController;
use Illuminate\Support\Facades\Route;

Route::get('/health', [ControlHealthController::class, 'show'])->name('health');

Route::get('/tenants', [ControlTenantController::class, 'index'])->name('tenants.index');
Route::get('/tenants/{tenant}', [ControlTenantController::class, 'show'])->name('tenants.show');
Route::get('/tenants/{tenant}/subscription', [ControlTenantController::class, 'subscription'])->name('tenants.subscription');
Route::post('/tenants/{tenant}/license/renew', [ControlTenantController::class, 'renewLicense'])->name('tenants.license.renew');

Route::get('/invoices', [ControlInvoiceController::class, 'index'])->name('invoices.index');
Route::get('/invoices/{invoice}', [ControlInvoiceController::class, 'show'])->name('invoices.show');
Route::post('/invoices', [ControlInvoiceController::class, 'store'])->name('invoices.store');
Route::post('/invoices/{invoice}/payments', [ControlInvoiceController::class, 'storePayment'])->name('invoices.payments.store');
Route::post('/invoices/{invoice}/void', [ControlInvoiceController::class, 'void'])->name('invoices.void');
