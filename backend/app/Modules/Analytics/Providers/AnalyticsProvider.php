<?php

namespace App\Modules\Analytics\Providers;

use App\Modules\Analytics\Listeners\BustDashboardCache;
use App\Modules\Inventory\Events\StockChanged;
use App\Modules\PurchaseOrder\Events\PurchaseOrderReceived;
use App\Modules\Sales\Events\SalesOrderConfirmed;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;

class AnalyticsProvider extends ServiceProvider
{
    public function register(): void
    {
        // Register any module-specific services here
    }

    public function boot(): void
    {
        // Load the module's API routes
        Route::prefix('api')
            ->middleware('api')
            ->group(__DIR__.'/../routes.php');

        // Load the module's views
        $this->loadViewsFrom(__DIR__.'/../Resources/views', 'analytics');

        // Bust cache on relevant events
        Event::listen(
            StockChanged::class,
            [BustDashboardCache::class, 'handle']
        );

        Event::listen(
            PurchaseOrderReceived::class,
            [BustDashboardCache::class, 'handle']
        );

        Event::listen(
            SalesOrderConfirmed::class,
            [BustDashboardCache::class, 'handle']
        );
    }
}
