<?php

use App\Modules\Analytics\Providers\AnalyticsProvider;
use App\Modules\Auth\Providers\AuthServiceProvider;
use App\Modules\Inventory\Providers\InventoryProvider;
use App\Modules\Notification\Providers\NotificationProvider;
use App\Modules\PurchaseOrder\Providers\PurchaseOrderProvider;
use App\Modules\Sales\Providers\SalesProvider;
use App\Modules\Supplier\Providers\SupplierProvider;
use App\Providers\AppServiceProvider;

return [
    AuthServiceProvider::class,
    InventoryProvider::class,
    SupplierProvider::class,
    PurchaseOrderProvider::class,
    NotificationProvider::class,
    AnalyticsProvider::class,
    SalesProvider::class,
    AppServiceProvider::class,
];
