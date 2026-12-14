<?php

namespace App\Modules\Analytics\Services;

use App\Models\Inventory\Product;
use App\Models\Sales\SalesOrder;
use App\Models\Supplier\Supplier;
use App\Modules\PurchaseOrder\Enums\PurchaseOrderStatus;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

class ReportService
{
    /**
     * Get inventory valuation data broken down by category.
     */
    public function getInventoryValuationData(): array
    {
        $valuation = DB::table('products')
            ->leftJoin('stock_levels', 'products.id', '=', 'stock_levels.product_id')
            ->leftJoin('categories', 'products.category_id', '=', 'categories.id')
            ->select(
                'categories.name as category_name',
                DB::raw('COALESCE(SUM(stock_levels.current_stock), 0) as total_stock'),
                DB::raw('COALESCE(SUM(products.cost_price * stock_levels.current_stock), 0) as total_cost_value'),
                DB::raw('COALESCE(SUM(products.unit_price * stock_levels.current_stock), 0) as total_retail_value')
            )
            ->whereNull('products.deleted_at')
            ->groupBy('categories.id', 'categories.name')
            ->get();

        $totals = [
            'stock' => $valuation->sum('total_stock'),
            'cost_value' => $valuation->sum('total_cost_value'),
            'retail_value' => $valuation->sum('total_retail_value'),
            'potential_profit' => $valuation->sum('total_retail_value') - $valuation->sum('total_cost_value'),
        ];

        return [
            'breakdown' => $valuation,
            'totals' => $totals,
            'generated_at' => now()->toDateTimeString(),
        ];
    }

    /**
     * Get sales performance summary for a given period or custom range.
     */
    public function getSalesPerformanceData(?string $from = null, ?string $to = null, string $period = 'month'): array
    {
        if ($from && $to) {
            $startDate = Carbon::parse($from)->startOfDay();
            $endDate = Carbon::parse($to)->endOfDay();
            $period = 'custom';
        } else {
            $startDate = match ($period) {
                'week' => now()->startOfWeek(),
                'year' => now()->startOfYear(),
                default => now()->startOfMonth(),
            };
            $endDate = now();
        }

        $sales = SalesOrder::where('status', '!=', 'cancelled')
            ->whereBetween('order_date', [$startDate, $endDate])
            ->select(
                DB::raw('DATE(order_date) as date'),
                DB::raw('COUNT(*) as order_count'),
                DB::raw('SUM(grand_total) as revenue'),
                DB::raw('SUM(total_amount - discount_amount) as net_sales')
            )
            ->groupBy('date')
            ->orderBy('date')
            ->get();

        $topProducts = DB::table('sales_order_items')
            ->join('sales_orders', 'sales_order_items.sales_order_id', '=', 'sales_orders.id')
            ->join('products', 'sales_order_items.product_id', '=', 'products.id')
            ->where('sales_orders.status', '!=', 'cancelled')
            ->whereBetween('sales_orders.order_date', [$startDate, $endDate])
            ->select(
                'products.name',
                'products.sku',
                DB::raw('SUM(sales_order_items.quantity) as units_sold'),
                DB::raw('SUM(sales_order_items.subtotal) as total_revenue')
            )
            ->groupBy('products.id', 'products.name', 'products.sku')
            ->orderByDesc('total_revenue')
            ->limit(10)
            ->get();

        return [
            'period' => $period,
            'range' => ['from' => $startDate->toDateString(), 'to' => $endDate->toDateString()],
            'daily_sales' => $sales,
            'top_products' => $topProducts,
            'summary' => [
                'total_revenue' => $sales->sum('revenue'),
                'total_orders' => $sales->sum('order_count'),
                'avg_order_value' => $sales->sum('order_count') > 0 ? $sales->sum('revenue') / $sales->sum('order_count') : 0,
            ],
        ];
    }

    /**
     * Get low stock items with detailed supplier information.
     */
    public function getLowStockData(): array
    {
        // Fetch AI Forecasts
        $forecasts = $this->getInventoryForecast();

        // Filter for low stock statuses
        $lowStockItems = array_values(array_filter($forecasts, function ($item) {
            return in_array($item['status'], ['out_of_stock', 'critical', 'warning', 'low']);
        }));

        $productIds = array_column($lowStockItems, 'id');

        if (empty($productIds)) {
            return [];
        }

        // Fetch Supplier details for these products
        $supplierData = DB::table('product_supplier')
            ->join('suppliers', 'product_supplier.supplier_id', '=', 'suppliers.id')
            ->whereIn('product_supplier.product_id', $productIds)
            ->where('product_supplier.is_preferred', true)
            ->pluck('suppliers.name', 'product_supplier.product_id');

        // Map data back
        return array_map(function ($item) use ($supplierData) {
            return [
                'id' => $item['id'],
                'name' => $item['name'],
                'sku' => $item['sku'],
                // Display the dynamic AI reorder point if available
                'reorder_point' => $item['ai_reorder_point'] ?? 0,
                // Suggest order quantity (e.g., 30 days of demand)
                'reorder_quantity' => $item['predicted_demand_30d'] ?: 50,
                'forecast_method' => $item['forecast_method'],
                'total_stock' => $item['current_stock'],
                'preferred_supplier' => $supplierData[$item['id']] ?? 'Unknown',
                'status' => $item['status'],
                'days_remaining' => $item['days_remaining'],
            ];
        }, $lowStockItems);
    }

    /**
     * Get inventory logs with optional date filtering and pagination.
     */
    public function getInventoryLogs(?string $from = null, ?string $to = null, ?int $perPage = null)
    {
        $query = DB::table('inventory_logs')
            ->join('products', 'inventory_logs.product_id', '=', 'products.id')
            ->leftJoin('users', 'inventory_logs.user_id', '=', 'users.id');

        if ($from && $to) {
            $query->whereBetween('inventory_logs.created_at', [
                Carbon::parse($from)->startOfDay(),
                Carbon::parse($to)->endOfDay(),
            ]);
        }

        $query->select(
            'inventory_logs.id',
            'products.name as product_name',
            'users.full_name as user_name',
            'inventory_logs.type as change_type',
            'inventory_logs.quantity_change',
            'inventory_logs.quantity_after as new_stock',
            'inventory_logs.notes as reason',
            'inventory_logs.created_at'
        )->orderByDesc('inventory_logs.created_at');

        if ($perPage) {
            return $query->paginate($perPage);
        }

        return $query->get()->toArray();
    }

    /**
     * AI predictions older than this are ignored. The training job runs nightly,
     * so 48 hours allows one missed run before falling back to the sales average.
     */
    public const AI_PREDICTION_MAX_AGE_HOURS = 48;

    public const METHOD_AI = 'ai_model';

    public const METHOD_SALES_AVERAGE = 'sales_average';

    /** Used when the preferred supplier has no lead-time prediction. */
    public const DEFAULT_LEAD_TIME_DAYS = 7.0;

    public const DEFAULT_LEAD_TIME_STD_DEV_DAYS = 2.0;

    /**
     * Get inventory forecast integrating ML Predictions from Prophet model.
     *
     * Per product, demand comes from the Prophet forecast when recent predictions
     * exist (forecast_method = "ai_model"); otherwise it falls back to the average
     * daily sales of the last 30 days (forecast_method = "sales_average").
     */
    public function getInventoryForecast(): array
    {
        $lookbackDays = 30;
        $startDate = now()->subDays($lookbackDays)->toDateString();

        // 1. Average daily sales per product over the 30 complete days before today
        //    (the same window as σd below; today's partial sales would pull the average down)
        $velocity = DB::table('sales_order_items')
            ->join('sales_orders', 'sales_order_items.sales_order_id', '=', 'sales_orders.id')
            ->where('sales_orders.status', '!=', 'cancelled')
            ->whereNull('sales_orders.deleted_at')
            ->where('sales_orders.order_date', '>=', $startDate)
            ->where('sales_orders.order_date', '<', now()->toDateString())
            ->select(
                'sales_order_items.product_id',
                DB::raw("SUM(sales_order_items.quantity) / {$lookbackDays} as daily_velocity"),
                DB::raw('SUM(sales_order_items.quantity) as total_sold')
            )
            ->groupBy('sales_order_items.product_id')
            ->get()
            ->keyBy('product_id');

        // 1b. Day-to-day variation of demand (σd) over the 30 complete days before today
        $demandStdDevs = $this->dailyDemandStdDevs($startDate, $lookbackDays);

        // 2. Get recent AI Predictions for the next 30 days
        $aiPredictions = DB::table('predictions')
            ->where('type', 'demand')
            ->where('target_date', '>=', now()->toDateString())
            ->where('target_date', '<=', now()->addDays(30)->toDateString())
            ->where('created_at', '>=', now()->subHours(self::AI_PREDICTION_MAX_AGE_HOURS))
            ->orderBy('target_date')
            ->get()
            ->groupBy('product_id');

        // 3. Get current stock levels and supplier lead times
        $products = DB::table('products')
            ->leftJoin('stock_levels', 'products.id', '=', 'stock_levels.product_id')
            ->leftJoin('product_supplier', function ($join) {
                $join->on('products.id', '=', 'product_supplier.product_id')
                    ->where('product_supplier.is_preferred', true);
            })
            ->leftJoin('predictions as lead_time_predictions', function ($join) {
                $join->on('product_supplier.supplier_id', '=', 'lead_time_predictions.supplier_id')
                    ->where('lead_time_predictions.type', 'lead_time');
            })
            ->select(
                'products.id',
                'products.name',
                'products.sku',
                DB::raw('COALESCE(SUM(stock_levels.current_stock), 0) as total_stock'),
                'lead_time_predictions.predicted_value as ai_lead_time',
                'lead_time_predictions.std_dev_days as ai_lead_time_std_dev'
            )
            ->whereNull('products.deleted_at')
            ->groupBy('products.id', 'products.name', 'products.sku', 'ai_lead_time', 'ai_lead_time_std_dev')
            ->get();

        // 4. Map forecasting data
        $forecast = $products->map(function ($product) use ($velocity, $aiPredictions, $demandStdDevs) {
            $productVelocity = $velocity->get($product->id);
            $dailyVelocity = $productVelocity ? (float) $productVelocity->daily_velocity : 0;
            $stock = (int) $product->total_stock;

            // Use the AI forecast when this product has recent predictions,
            // otherwise fall back to the 30-day sales average (sales velocity).
            $productPredictions = $aiPredictions->get($product->id, collect());
            $usesAi = $productPredictions->isNotEmpty();
            $aiPredictedDemand30d = $productPredictions->sum('predicted_value');
            $aiAvgDailyDemand = $usesAi ? $productPredictions->avg('predicted_value') : 0.0;

            $effectiveDailyDemand = $usesAi ? (float) $aiAvgDailyDemand : $dailyVelocity;
            $daysRemaining = $effectiveDailyDemand > 0 ? (int) floor($stock / $effectiveDailyDemand) : 999;

            // Safety stock for variable demand and variable lead time (see SafetyStockCalculator)
            $demandStdDev = $demandStdDevs[$product->id] ?? 0.0;
            $expectedLt = $product->ai_lead_time ? (float) $product->ai_lead_time : self::DEFAULT_LEAD_TIME_DAYS;
            $stdDevLt = $product->ai_lead_time_std_dev !== null ? (float) $product->ai_lead_time_std_dev : self::DEFAULT_LEAD_TIME_STD_DEV_DAYS;
            $aiSafetyStock = SafetyStockCalculator::calculate($effectiveDailyDemand, $demandStdDev, $expectedLt, $stdDevLt);

            // Reorder point is expected lead time demand + safety stock
            $aiReorderPoint = (int) round(($expectedLt * $effectiveDailyDemand) + $aiSafetyStock);

            return [
                'id' => $product->id,
                'name' => $product->name,
                'sku' => $product->sku,
                'current_stock' => $stock,
                'daily_velocity' => round($dailyVelocity, 2),
                'total_sold_30d' => $productVelocity ? (int) $productVelocity->total_sold : 0,
                'days_remaining' => $daysRemaining,
                'estimated_stock_out' => $daysRemaining < 999 ? now()->addDays($daysRemaining)->toDateString() : 'N/A',
                'status' => $this->getForecastStatus($daysRemaining, $stock, $aiReorderPoint),
                // Which calculation produced the demand numbers: "ai_model" or "sales_average"
                'forecast_method' => $usesAi ? self::METHOD_AI : self::METHOD_SALES_AVERAGE,
                'predicted_demand_30d' => (int) round($effectiveDailyDemand * 30),
                // AI Fields
                'ai_predicted_demand_30d' => round($aiPredictedDemand30d),
                'ai_safety_stock' => $aiSafetyStock,
                // The inputs of the safety stock formula, so the number can be explained
                'safety_stock_inputs' => [
                    'avg_daily_demand' => round($effectiveDailyDemand, 4),
                    'demand_std_dev' => round($demandStdDev, 4),
                    'lead_time_days' => round($expectedLt, 4),
                    'lead_time_std_dev_days' => round($stdDevLt, 4),
                ],
                'ai_reorder_point' => $aiReorderPoint,
                'chart_data' => $productPredictions->map(function ($p) {
                    return [
                        'date' => $p->target_date,
                        'demand' => $p->predicted_value,
                        'lower' => $p->confidence_lower,
                        'upper' => $p->confidence_upper,
                    ];
                })->values()->toArray(),
            ];
        })->sortBy('days_remaining')->values()->toArray();

        return $forecast;
    }

    /**
     * Sample standard deviation of units sold per day, per product, over the
     * $days complete days starting at $startDate (today excluded, it isn't over).
     * Days without sales count as 0. Cancelled and deleted orders are ignored.
     *
     * @return array<int, float> product id => σd
     */
    private function dailyDemandStdDevs(string $startDate, int $days): array
    {
        $rows = DB::table('sales_order_items')
            ->join('sales_orders', 'sales_order_items.sales_order_id', '=', 'sales_orders.id')
            ->where('sales_orders.status', '!=', 'cancelled')
            ->whereNull('sales_orders.deleted_at')
            ->where('sales_orders.order_date', '>=', $startDate)
            ->where('sales_orders.order_date', '<', now()->toDateString())
            ->select(
                'sales_order_items.product_id',
                DB::raw('SUM(sales_order_items.quantity) as units')
            )
            ->groupBy('sales_order_items.product_id', 'sales_orders.order_date')
            ->get()
            ->groupBy('product_id');

        $stdDevs = [];
        foreach ($rows as $productId => $salesDays) {
            // Days with sales; the remaining days of the window had 0 sales.
            $values = array_pad($salesDays->pluck('units')->map(fn ($u) => (float) $u)->all(), $days, 0.0);
            $mean = array_sum($values) / $days;
            $sumSquares = array_sum(array_map(fn ($v) => ($v - $mean) ** 2, $values));
            $stdDevs[(int) $productId] = sqrt($sumSquares / ($days - 1));
        }

        return $stdDevs;
    }

    /**
     * Determine forecast status based on AI dynamic thresholds.
     */
    private function getForecastStatus(int $days, int $stock, int $reorderPoint): string
    {
        if ($stock <= 0) {
            return 'out_of_stock';
        }
        if ($stock <= $reorderPoint) {
            return 'critical';
        } // Hit AI Reorder Point + Safety Stock
        if ($stock <= $reorderPoint * 1.5) {
            return 'warning';
        }
        if ($days <= 30) {
            return 'low';
        }

        return 'healthy';
    }

    public function getSupplierPerformance(): array
    {
        $suppliers = Supplier::with(['purchaseOrders' => function ($query) {
            $query->where('status', PurchaseOrderStatus::Received->value)
                ->with('items');
        }])->get();

        $suppliersData = $suppliers->map(function ($supplier) {
            $receivedOrders = $supplier->purchaseOrders;
            $totalOrders = $receivedOrders->count();

            // No received orders yet: there is nothing to measure, so report no
            // figures instead of a perfect score.
            if ($totalOrders === 0) {
                return [
                    'id' => $supplier->id,
                    'name' => $supplier->name,
                    'on_time_rate' => null,
                    'fulfillment_rate' => null,
                    'avg_lead_time' => null,
                    'total_orders' => 0,
                    'total_spend' => 0,
                    'rating' => null,
                    'status' => 'no_data',
                ];
            }

            $onTimeOrders = $receivedOrders->filter(function ($order) {
                if (! $order->exp_delivery) {
                    return true;
                }

                // Delivered on or before the expected date (received_at is set when fully received)
                return $order->received_at && $order->received_at->copy()->startOfDay()->lte($order->exp_delivery);
            })->count();

            $totalOrdered = 0;
            $totalReceived = 0;
            $totalLeadTime = 0;
            $totalSpend = 0;

            foreach ($receivedOrders as $order) {
                $totalOrdered += $order->items->sum('qty_ordered');
                $totalReceived += $order->items->sum('qty_received');
                // Lead time: from the order date to the actual delivery
                $orderedOn = $order->order_date ?? $order->created_at;
                $totalLeadTime += $order->received_at ? $orderedOn->copy()->startOfDay()->diffInDays($order->received_at->copy()->startOfDay()) : 0;
                $totalSpend += (float) $order->total_amount;
            }

            $onTimeRate = ($onTimeOrders / $totalOrders) * 100;
            $fulfillmentRate = ($totalOrdered > 0) ? ($totalReceived / $totalOrdered) * 100 : 100;
            $avgLeadTime = $totalLeadTime / $totalOrders;

            return [
                'id' => $supplier->id,
                'name' => $supplier->name,
                'on_time_rate' => round($onTimeRate, 1),
                'fulfillment_rate' => round($fulfillmentRate, 1),
                'avg_lead_time' => round($avgLeadTime, 1),
                'total_orders' => $totalOrders,
                'total_spend' => round($totalSpend, 2),
                // Average of the two rates, on a 0-5 scale.
                'rating' => round(($onTimeRate + $fulfillmentRate) / 40, 1),
                'status' => $this->getSupplierPerformanceStatus($onTimeRate, $fulfillmentRate),
            ];
        });

        // Averages and rankings only use suppliers that have received orders.
        $measured = $suppliersData->where('total_orders', '>', 0);
        $topPerformers = $measured->sortByDesc('rating')->take(5)->values();

        return [
            'suppliers' => $suppliersData->values()->toArray(),
            'top_performers' => $topPerformers->toArray(),
            'summary' => [
                'avg_reliability' => round($measured->avg('on_time_rate') ?? 0, 1),
                'fulfillment_rate' => round($measured->avg('fulfillment_rate') ?? 0, 1),
                'avg_lead_time' => round($measured->avg('avg_lead_time') ?? 0, 1),
                'total_vendors' => $suppliersData->count(),
                'top_vendor' => $topPerformers->first(),
            ],
        ];
    }

    private function getSupplierPerformanceStatus($onTime, $fulfillment): string
    {
        $avg = ($onTime + $fulfillment) / 2;
        if ($avg >= 90) {
            return 'excellent';
        }
        if ($avg >= 75) {
            return 'good';
        }
        if ($avg >= 50) {
            return 'average';
        }

        return 'poor';
    }
}
