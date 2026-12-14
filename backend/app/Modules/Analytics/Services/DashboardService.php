<?php

namespace App\Modules\Analytics\Services;

use App\Models\Inventory\Product;
use App\Models\Purchase\PurchaseOrder;
use App\Models\Sales\SalesOrder;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

class DashboardService
{
    /** Forecast statuses that mean stock is at or below the computed reorder point. */
    private const REORDER_STATUSES = ['out_of_stock', 'critical'];

    /** "Stock-out soon" means the forecast expects the product to run out within this many days. */
    private const STOCK_OUT_SOON_DAYS = 7;

    public function getDashboardStats(): array
    {
        // One forecast feeds every stock alert, so the dashboard agrees with the forecast report.
        $forecast = (new ReportService)->getInventoryForecast();

        return [
            'kpis' => [
                'total_skus' => $this->getTotalSkus(),
                'total_stock_value' => $this->getTotalStockValue(),
                'low_stock_count' => count($this->reorderItems($forecast)),
                'open_po_count' => $this->getOpenPOCount(),
                'monthly_sales' => $this->getMonthlySales(),
                'pending_sales_count' => $this->getPendingSalesCount(),
                'total_logs_count' => $this->getLogsCount(),
                'stock_out_soon' => $this->getStockOutSoonCount($forecast),
            ],
            'charts' => [
                'stock_movements' => $this->getStockMovements(),
                'category_value' => $this->getCategoryValue(),
            ],
            'widgets' => [
                'low_stock_items' => $this->getLowStockItems($forecast),
                'recent_activity' => $this->getRecentActivity(),
            ],
        ];
    }

    private function getLogsCount(): int
    {
        return DB::table('inventory_logs')->count();
    }

    private function getStockOutSoonCount(array $forecast): int
    {
        return count(array_filter($forecast, function ($p) {
            return $p['current_stock'] > 0 && $p['days_remaining'] <= self::STOCK_OUT_SOON_DAYS;
        }));
    }

    /** Products at or below their computed reorder point, most urgent first. */
    private function reorderItems(array $forecast): array
    {
        return array_values(array_filter($forecast, function ($p) {
            return in_array($p['status'], self::REORDER_STATUSES, true);
        }));
    }

    private function getRecentActivity(int $limit = 5): array
    {
        return DB::table('inventory_logs')
            ->join('products', 'inventory_logs.product_id', '=', 'products.id')
            ->leftJoin('users', 'inventory_logs.user_id', '=', 'users.id')
            ->select(
                'inventory_logs.id',
                'products.name as product_name',
                'users.full_name as user_name',
                'inventory_logs.type as change_type',
                'inventory_logs.quantity_change',
                'inventory_logs.created_at'
            )
            ->orderByDesc('inventory_logs.created_at')
            ->limit($limit)
            ->get()
            ->toArray();
    }

    private function getTotalSkus(): int
    {
        return Product::where('is_active', true)->count();
    }

    private function getTotalStockValue(): float
    {
        // Value = sum(product.cost_price * stock_levels.current_stock)
        return (float) DB::table('stock_levels')
            ->join('products', 'stock_levels.product_id', '=', 'products.id')
            ->selectRaw('SUM(products.cost_price * stock_levels.current_stock) as total_value')
            ->value('total_value') ?? 0;
    }

    private function getOpenPOCount(): int
    {
        return PurchaseOrder::whereIn('status', ['draft', 'submitted', 'confirmed'])->count();
    }

    private function getMonthlySales(): float
    {
        return (float) SalesOrder::where('status', '!=', 'cancelled')
            ->whereBetween('order_date', [Carbon::now()->startOfMonth(), Carbon::now()->endOfMonth()])
            ->sum('grand_total');
    }

    private function getPendingSalesCount(): int
    {
        return SalesOrder::where('status', 'pending')->count();
    }

    private function getStockMovements(): array
    {
        $days = 7;
        $endDate = Carbon::now()->endOfDay();
        $startDate = Carbon::now()->subDays($days - 1)->startOfDay();

        $logs = DB::table('inventory_logs')
            ->selectRaw('DATE(created_at) as date, type, SUM(quantity_change) as total_change')
            ->whereBetween('created_at', [$startDate, $endDate])
            ->groupBy('date', 'type')
            ->get();

        $movements = [];
        for ($i = 0; $i < $days; $i++) {
            $date = Carbon::now()->subDays($days - 1 - $i)->format('Y-m-d');
            $movements[$date] = [
                'date' => Carbon::now()->subDays($days - 1 - $i)->format('M d'),
                'received' => 0,
                'issued' => 0,
            ];
        }

        foreach ($logs as $log) {
            $dateFormatted = Carbon::parse($log->date)->format('Y-m-d');
            if (isset($movements[$dateFormatted])) {
                if (in_array($log->type, ['receipt', 'return'])) {
                    $movements[$dateFormatted]['received'] += $log->total_change;
                } elseif (in_array($log->type, ['sale', 'damage'])) {
                    $movements[$dateFormatted]['issued'] += abs($log->total_change); // Ensure issued is positive
                } elseif ($log->type === 'adjustment') {
                    if ($log->total_change > 0) {
                        $movements[$dateFormatted]['received'] += $log->total_change;
                    } else {
                        $movements[$dateFormatted]['issued'] += abs($log->total_change);
                    }
                }
            }
        }

        return array_values($movements);
    }

    private function getCategoryValue(): array
    {
        $categories = DB::table('stock_levels')
            ->join('products', 'stock_levels.product_id', '=', 'products.id')
            ->leftJoin('categories', 'products.category_id', '=', 'categories.id')
            ->selectRaw("COALESCE(categories.name, 'Uncategorized') as category_name, SUM(products.cost_price * stock_levels.current_stock) as value")
            ->groupBy('category_name')
            ->orderByDesc('value')
            ->limit(5)
            ->get();

        return $categories->map(function ($item) {
            return [
                'name' => $item->category_name,
                'value' => (float) $item->value,
            ];
        })->toArray();
    }

    private function getLowStockItems(array $forecast): array
    {
        $items = array_slice($this->reorderItems($forecast), 0, 10);

        return array_map(function ($p) {
            return [
                'id' => $p['id'],
                'name' => $p['name'],
                'sku' => $p['sku'],
                'reorder_point' => $p['ai_reorder_point'],
                'total_stock' => $p['current_stock'],
            ];
        }, $items);
    }
}
