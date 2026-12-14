<?php

namespace App\Modules\Inventory\Listeners;

use App\Models\Inventory\Product;
use App\Modules\Inventory\Events\LowStockDetected;
use App\Modules\Inventory\Events\OverstockDetected;
use App\Modules\Inventory\Events\StockChanged;

class CheckStockLevels
{
    /**
     * Handle the event: if a product's total available stock is at or below
     * its reorder point, fire a LowStockDetected event; if it exceeds the
     * overstock threshold (reorder_point * 3), fire an OverstockDetected event,
     * once: only for the change that takes stock across the threshold. Further
     * receipts while already overstocked, and removals, raise no new alert.
     */
    public function handle(StockChanged $event): void
    {
        $product = Product::with('stockLevels')->find($event->productId);

        if (! $product) {
            return;
        }

        $totalAvailable = (int) $product->stockLevels->sum('current_stock');
        $reorderPoint = (int) $product->reorder_point;

        if ($totalAvailable <= $reorderPoint) {
            event(new LowStockDetected(
                productId: $product->id,
                currentStock: $totalAvailable,
                reorderPoint: $reorderPoint,
            ));

            return;
        }

        $threshold = $reorderPoint * 3;

        $totalBefore = $totalAvailable - ($event->quantityAfter - $event->quantityBefore);
        $crossedThreshold = $totalBefore <= $threshold && $totalAvailable > $threshold;

        if ($reorderPoint > 0 && $crossedThreshold) {
            event(new OverstockDetected(
                productId: $product->id,
                currentStock: $totalAvailable,
                threshold: $threshold,
            ));
        }
    }
}
