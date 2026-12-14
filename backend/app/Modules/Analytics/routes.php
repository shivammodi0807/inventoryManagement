<?php

use App\Modules\Analytics\Controllers\DashboardController;
use App\Modules\Analytics\Controllers\ReportController;
use Illuminate\Support\Facades\Route;

Route::middleware(['auth:sanctum'])->group(function () {
    Route::get('/dashboard/stats', [DashboardController::class, 'stats']);

    // Reports and their PDF exports need the "view report" permission.
    Route::middleware('permission:view,report')->group(function () {
        Route::get('/reports/inventory-valuation', [ReportController::class, 'inventoryValuation']);
        Route::get('/reports/sales-performance', [ReportController::class, 'salesPerformance']);
        Route::get('/reports/low-stock', [ReportController::class, 'lowStockReport']);
        Route::get('/reports/audit-logs', [ReportController::class, 'auditLogs']);
        Route::get('/reports/supplier-performance', [ReportController::class, 'supplierPerformance']);
        Route::get('/reports/inventory-forecast', [ReportController::class, 'inventoryForecast']);

        // Exports
        Route::get('/reports/export/inventory-valuation', [ReportController::class, 'exportInventoryValuation']);
        Route::get('/reports/export/sales-performance', [ReportController::class, 'exportSalesPerformance']);
        Route::get('/reports/export/low-stock', [ReportController::class, 'exportLowStock']);
        Route::get('/reports/export/audit-logs', [ReportController::class, 'exportAuditLogs']);
        Route::get('/reports/export/supplier-performance', [ReportController::class, 'exportSupplierPerformance']);
    });
});
