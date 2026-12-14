<?php

use App\Modules\Sales\Controllers\CustomerController;
use App\Modules\Sales\Controllers\InvoiceController;
use App\Modules\Sales\Controllers\SalesOrderController;
use Illuminate\Support\Facades\Route;

Route::prefix('sales')->middleware('auth:sanctum')->group(function () {
    // Customers
    Route::get('customers', [CustomerController::class, 'index'])->middleware('permission:view,sales');
    Route::post('customers', [CustomerController::class, 'store'])->middleware('permission:create,sales');
    Route::get('customers/{id}', [CustomerController::class, 'show'])->middleware('permission:view,sales');
    Route::match(['put', 'patch'], 'customers/{id}', [CustomerController::class, 'update'])->middleware('permission:edit,sales');
    Route::delete('customers/{id}', [CustomerController::class, 'destroy'])->middleware('permission:delete,sales');

    // Sales Orders
    Route::get('orders', [SalesOrderController::class, 'index'])->middleware('permission:view,sales');
    Route::post('orders', [SalesOrderController::class, 'store'])->middleware('permission:create,sales');
    Route::get('orders/stats', [SalesOrderController::class, 'stats'])->middleware('permission:view,sales');
    Route::get('orders/{id}', [SalesOrderController::class, 'show'])->middleware('permission:view,sales');
    Route::post('orders/{id}/confirm', [SalesOrderController::class, 'confirm'])->middleware('permission:edit,sales');
    Route::post('orders/{id}/cancel', [SalesOrderController::class, 'cancel'])->middleware('permission:edit,sales');
    Route::post('orders/{id}/ship', [SalesOrderController::class, 'ship'])->middleware('permission:edit,sales');
    Route::post('orders/{id}/deliver', [SalesOrderController::class, 'deliver'])->middleware('permission:edit,sales');

    // Invoices
    Route::get('invoices/stats', [InvoiceController::class, 'stats'])->middleware('permission:view,sales');
    Route::get('invoices', [InvoiceController::class, 'index'])->middleware('permission:view,sales');
    Route::post('orders/{orderId}/invoice', [InvoiceController::class, 'generate'])->middleware('permission:edit,sales');
    Route::get('invoices/{id}/export', [InvoiceController::class, 'export'])->middleware('permission:view,sales');
    Route::post('invoices/{id}/payments', [InvoiceController::class, 'recordPayment'])->middleware('permission:edit,sales');
});
