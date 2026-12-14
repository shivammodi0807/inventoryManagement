<?php

namespace Database\Seeders;

use App\Models\Auth\User;
use App\Models\Inventory\Category;
use App\Models\Inventory\Product;
use App\Models\Inventory\Unit;
use Carbon\CarbonImmutable;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

/**
 * Demo history for the forecasting features: ~180 days of sales for 20 products
 * and purchase orders from 4 suppliers with different delivery behaviour, plus
 * 2 recently launched products with only 3 weeks of sales. Those are too new to
 * train a model on (the ML service needs 30 days), so the forecast genuinely
 * falls back to their sales average.
 *
 * Deterministic: a fixed random seed means the same quantities, customers and
 * lead times every run. Dates are anchored to "today" so the history always ends
 * yesterday and forecasts always point into the future.
 *
 * Demand per product per day =
 *   base level × weekly pattern × trend over the period × random noise
 */
class DemoForecastDataSeeder extends Seeder
{
    public const SEED = 20261211;

    public const HISTORY_DAYS = 180;

    /** Multiplier per ISO weekday (1 = Monday … 7 = Sunday): busy Fri/Sat, quiet Sunday. */
    private const WEEKLY_PATTERN = [1 => 0.95, 2 => 0.9, 3 => 1.0, 4 => 1.05, 5 => 1.25, 6 => 1.45, 7 => 0.55];

    /**
     * [sku, name, category, unit price, cost price, base units/day, trend over 180 days]
     * trend 0.4 = demand grows 40% from the first to the last day.
     */
    private const PRODUCTS = [
        ['PH-AURA-128', 'Aura X1 Smartphone 128GB', 'Smartphones', 499, 380, 6, 0.30],
        ['PH-AURA-256', 'Aura X1 Smartphone 256GB', 'Smartphones', 599, 455, 3, 0.45],
        ['PH-NOVA-LITE', 'Nova Lite Smartphone', 'Smartphones', 249, 180, 9, -0.20],
        ['PH-CASE-CLR', 'Clear Phone Case', 'Smartphones', 15, 4, 22, 0.10],
        ['PH-GLASS-SP', 'Tempered Glass Screen Protector', 'Smartphones', 9, 2, 25, 0.05],
        ['LT-PRO-14', 'ProBook 14" Laptop', 'Laptops', 1199, 920, 2, 0.25],
        ['LT-AIR-13', 'AirLite 13" Laptop', 'Laptops', 899, 690, 3, 0.10],
        ['LT-BAG-15', 'Laptop Sleeve 15"', 'Laptops', 29, 11, 8, 0.00],
        ['LT-STAND-AL', 'Aluminium Laptop Stand', 'Laptops', 39, 15, 6, 0.35],
        ['EL-CHG-65W', 'USB-C Charger 65W', 'Electronics', 35, 14, 14, 0.20],
        ['EL-CBL-USBC', 'USB-C Cable 2m', 'Electronics', 12, 3, 20, 0.15],
        ['EL-EAR-BT', 'Wireless Earbuds', 'Electronics', 79, 41, 7, 0.50],
        ['EL-PWR-20K', 'Power Bank 20000mAh', 'Electronics', 45, 22, 5, -0.10],
        ['EL-MOUSE-W', 'Wireless Mouse', 'Electronics', 25, 10, 10, 0.00],
        ['EL-KB-MECH', 'Mechanical Keyboard', 'Electronics', 89, 48, 4, 0.20],
        ['CH-OFF-ERG', 'Ergonomic Office Chair', 'Chairs', 249, 150, 2, 0.15],
        ['CH-STOOL-BL', 'Bar Stool Black', 'Chairs', 69, 35, 3, -0.15],
        ['CH-GAME-RD', 'Gaming Chair Red', 'Chairs', 199, 120, 2, 0.40],
    ];

    /** Days of sales for the recently launched products (fewer than the 30 needed to train). */
    public const LAUNCH_DAYS = 21;

    /**
     * Recently launched products: [sku, name, category, unit price, cost price, base units/day, supplier index].
     * Generated after everything else with their own random seed, so adding them
     * does not change any of the data above.
     */
    private const NEW_PRODUCTS = [
        ['EL-WATCH-PLS', 'Pulse Smartwatch', 'Electronics', 149, 90, 4, 3],
        ['LT-DOCK-USBC', 'USB-C Docking Station', 'Laptops', 119, 70, 3, 1],
    ];

    /** [name, city, country, mean lead time (days), spread (days)] */
    /** Days of stock movements written to the inventory audit log (inventory_logs). */
    private const LOG_DAYS = 30;

    private const SUPPLIERS = [
        ['Northwind Components', 'Pune', 'India', 5, 1],
        ['Harbor Freight Partners', 'Chennai', 'India', 9, 3],
        ['Summit Furniture Co', 'Jaipur', 'India', 14, 2],
        ['Rapid Gadgets Ltd', 'Bengaluru', 'India', 7, 4],
    ];

    public function run(): void
    {
        mt_srand(self::SEED);

        $user = User::first();
        $unit = Unit::where('symbol', 'pc')->first();
        if (! $user || ! $unit) {
            $this->command?->error('Run the base seeders (users, units) before DemoForecastDataSeeder.');

            return;
        }

        $today = CarbonImmutable::today();
        $start = $today->subDays(self::HISTORY_DAYS);
        $now = now();

        $warehouseId = DB::table('warehouses')->orderBy('id')->value('id');
        $products = $this->seedProducts($user->id, $unit->id, $now);
        $supplierIds = $this->seedSuppliers($products, $now);
        $customerIds = $this->seedCustomers($now);

        $this->seedSales($products, $customerIds, $user->id, $warehouseId, $start, $today);
        $this->seedPurchaseOrders($supplierIds, $products, $user->id, $start, $today);
        $this->seedStock($products, $warehouseId, $now);

        $newProducts = $this->seedNewProducts($user->id, $unit->id, $supplierIds, $customerIds, $warehouseId, $today, $now);
        $this->seedInventoryLogs($user->id, $today);

        $this->command?->info(sprintf(
            'Demo forecast data: %d products with %d days of sales, %d launched %d days ago, %d suppliers.',
            count($products), self::HISTORY_DAYS, count($newProducts), self::LAUNCH_DAYS, count($supplierIds)
        ));
    }

    /**
     * @return array<int, array{id:int, base:float, trend:float, price:float, cost:float}>
     */
    private function seedProducts(int $userId, int $unitId, $now): array
    {
        $products = [];

        foreach (self::PRODUCTS as [$sku, $name, $categoryName, $price, $cost, $base, $trend]) {
            $categoryId = Category::firstOrCreate(['name' => $categoryName])->id;

            $product = Product::updateOrCreate(['sku' => $sku], [
                'name' => $name,
                'description' => "Demo product: {$name}",
                'category_id' => $categoryId,
                'unit_price' => $price,
                'cost_price' => $cost,
                'unit_id' => $unitId,
                'reorder_point' => (int) ceil($base * 7),
                'reorder_quantity' => (int) ceil($base * 30),
                'lead_time_days' => 7,
                'is_active' => true,
                'user_id' => $userId,
            ]);

            $products[] = ['id' => $product->id, 'base' => (float) $base, 'trend' => (float) $trend, 'price' => (float) $price, 'cost' => (float) $cost];
        }

        // Products created by ProductSeeder get a sales history too, so ~20 products have one.
        Product::whereNotIn('id', array_column($products, 'id'))->where('is_active', true)->get()
            ->each(function (Product $p) use (&$products) {
                $products[] = ['id' => $p->id, 'base' => 2.0, 'trend' => 0.2, 'price' => (float) $p->unit_price, 'cost' => (float) $p->cost_price];
            });

        return $products;
    }

    /**
     * @return array<int, array{id:int, mean:int, spread:int}>
     */
    private function seedSuppliers(array $products, $now): array
    {
        $suppliers = [];
        foreach (self::SUPPLIERS as $i => [$name, $city, $country, $mean, $spread]) {
            $id = DB::table('suppliers')->where('name', $name)->value('id') ?? DB::table('suppliers')->insertGetId([
                'name' => $name,
                'contact_name' => 'Demo Contact '.($i + 1),
                'email' => 'orders'.($i + 1).'@demo-supplier.test',
                'city' => $city,
                'country' => $country,
                'payment_terms' => 'Net 30',
                'rating' => 4.0,
                'is_active' => true,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
            $suppliers[] = ['id' => $id, 'mean' => $mean, 'spread' => $spread];
        }

        // Each product gets one preferred supplier (round robin).
        foreach ($products as $i => $product) {
            $supplier = $suppliers[$i % count($suppliers)];
            DB::table('product_supplier')->updateOrInsert(
                ['product_id' => $product['id'], 'supplier_id' => $supplier['id']],
                [
                    'cost_price' => $product['cost'],
                    'est_delivery_days' => $supplier['mean'],
                    'is_preferred' => true,
                    'min_order_qty' => 1,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]
            );
        }

        return $suppliers;
    }

    private function seedCustomers($now): array
    {
        $ids = [];
        for ($i = 1; $i <= 12; $i++) {
            $email = "customer{$i}@demo-customer.test";
            $ids[] = DB::table('customers')->where('email', $email)->value('id') ?? DB::table('customers')->insertGetId([
                'name' => "Demo Customer {$i}",
                'email' => $email,
                'is_active' => true,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        }

        return $ids;
    }

    private function seedSales(array $products, array $customerIds, int $userId, int $warehouseId, CarbonImmutable $start, CarbonImmutable $today): void
    {
        $orderSeq = 0;

        for ($day = 0; $day < self::HISTORY_DAYS; $day++) {
            $date = $start->addDays($day);
            $progress = $day / (self::HISTORY_DAYS - 1);

            // A handful of customer orders per day; each product's daily units go on one of them.
            $ordersToday = mt_rand(3, 6);
            $lines = array_fill(0, $ordersToday, []);

            foreach ($products as $product) {
                $mean = $product['base'] * self::WEEKLY_PATTERN[$date->dayOfWeekIso] * (1 + $product['trend'] * $progress);
                $qty = (int) round($mean + $this->gaussian() * sqrt($mean) * 0.8);
                if ($qty > 0) {
                    $lines[mt_rand(0, $ordersToday - 1)][] = [$product, $qty];
                }
            }

            $daysAgo = self::HISTORY_DAYS - $day;
            foreach ($lines as $orderLines) {
                if ($orderLines === []) {
                    continue;
                }

                // ~3% of orders are cancelled; the forecast must ignore them.
                $status = mt_rand(1, 100) <= 3 ? 'cancelled' : ($daysAgo > 7 ? 'delivered' : ($daysAgo > 2 ? 'shipped' : 'confirmed'));
                $total = array_sum(array_map(fn ($l) => $l[0]['price'] * $l[1], $orderLines));
                $tax = round($total * 0.18, 2);
                $createdAt = $date->setTime(mt_rand(9, 19), mt_rand(0, 59));

                $orderId = DB::table('sales_orders')->insertGetId([
                    'order_number' => sprintf('SO-DEMO-%05d', ++$orderSeq),
                    'customer_id' => $customerIds[mt_rand(0, count($customerIds) - 1)],
                    'user_id' => $userId,
                    'status' => $status,
                    'order_date' => $date->toDateString(),
                    'total_amount' => $total,
                    'discount_amount' => 0,
                    'tax_amount' => $tax,
                    'grand_total' => $total + $tax,
                    'created_at' => $createdAt,
                    'updated_at' => $createdAt,
                ]);

                DB::table('sales_order_items')->insert(array_map(fn ($l) => [
                    'sales_order_id' => $orderId,
                    'product_id' => $l[0]['id'],
                    'warehouse_id' => $warehouseId,
                    'quantity' => $l[1],
                    'unit_price' => $l[0]['price'],
                    'subtotal' => $l[0]['price'] * $l[1],
                    'created_at' => $createdAt,
                    'updated_at' => $createdAt,
                ], $orderLines));
            }
        }
    }

    private function seedPurchaseOrders(array $suppliers, array $products, int $userId, CarbonImmutable $start, CarbonImmutable $today): void
    {
        $seq = 0;

        foreach ($suppliers as $s => $supplier) {
            $supplierProducts = array_values(array_filter($products, fn ($p, $i) => $i % count($suppliers) === $s, ARRAY_FILTER_USE_BOTH));
            $date = $start->addDays(mt_rand(0, 4));

            while ($date->lt($today)) {
                // Lead time varies by supplier; deliveries in Nov–Jan run ~2 days slower.
                $winterDelay = in_array($date->month, [11, 12, 1], true) ? 2 : 0;
                $leadTime = max(1, (int) round($supplier['mean'] + $winterDelay + $this->gaussian() * $supplier['spread']));
                $deliveredOn = $date->addDays($leadTime);
                $delivered = $deliveredOn->lt($today);

                $items = [];
                $total = 0;
                foreach ($supplierProducts as $p) {
                    $qty = (int) ceil($p['base'] * 10);
                    $total += $qty * $p['cost'];
                    $items[] = [$p, $qty];
                }

                $createdAt = $date->setTime(10, 0);
                $poId = DB::table('purchase_orders')->insertGetId([
                    'order_number' => sprintf('PO-DEMO-%04d', ++$seq),
                    'supplier_id' => $supplier['id'],
                    'status' => $delivered ? 'received' : 'confirmed',
                    'order_date' => $date->toDateString(),
                    'exp_delivery' => $date->addDays($supplier['mean'])->toDateString(),
                    'received_at' => $delivered ? $deliveredOn->setTime(15, 0) : null,
                    'total_amount' => $total,
                    'description' => 'Demo purchase order',
                    'user_id' => $userId,
                    'created_at' => $createdAt,
                    'updated_at' => $delivered ? $deliveredOn->setTime(15, 0) : $createdAt,
                ]);

                DB::table('purchase_order_items')->insert(array_map(fn ($i) => [
                    'purchase_order_id' => $poId,
                    'product_id' => $i[0]['id'],
                    'qty_ordered' => $i[1],
                    'qty_received' => $delivered ? $i[1] : 0,
                    'cost_price' => $i[0]['cost'],
                    'created_at' => $createdAt,
                    'updated_at' => $createdAt,
                ], $items));

                $date = $date->addDays(mt_rand(6, 10));
            }
        }
    }

    /**
     * Recently launched products: product, preferred supplier, LAUNCH_DAYS of sales
     * (one order per product per day) and stock. Uses its own random seed so the
     * rest of the demo data stays identical.
     *
     * @return int[] product ids
     */
    private function seedNewProducts(int $userId, int $unitId, array $suppliers, array $customerIds, int $warehouseId, CarbonImmutable $today, $now): array
    {
        mt_srand(self::SEED + 1);
        $ids = [];
        $orderSeq = 0;

        foreach (self::NEW_PRODUCTS as [$sku, $name, $categoryName, $price, $cost, $base, $supplierIndex]) {
            $product = Product::updateOrCreate(['sku' => $sku], [
                'name' => $name,
                'description' => "Demo product: {$name} (launched ".self::LAUNCH_DAYS.' days ago)',
                'category_id' => Category::firstOrCreate(['name' => $categoryName])->id,
                'unit_price' => $price,
                'cost_price' => $cost,
                'unit_id' => $unitId,
                'reorder_point' => (int) ceil($base * 7),
                'reorder_quantity' => (int) ceil($base * 30),
                'lead_time_days' => 7,
                'is_active' => true,
                'user_id' => $userId,
            ]);
            $ids[] = $product->id;

            $supplier = $suppliers[$supplierIndex];
            DB::table('product_supplier')->updateOrInsert(
                ['product_id' => $product->id, 'supplier_id' => $supplier['id']],
                [
                    'cost_price' => $cost,
                    'est_delivery_days' => $supplier['mean'],
                    'is_preferred' => true,
                    'min_order_qty' => 1,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]
            );

            for ($daysAgo = self::LAUNCH_DAYS; $daysAgo >= 1; $daysAgo--) {
                $date = $today->subDays($daysAgo);
                $mean = $base * self::WEEKLY_PATTERN[$date->dayOfWeekIso];
                $qty = (int) round($mean + $this->gaussian() * sqrt($mean) * 0.8);
                if ($qty <= 0) {
                    continue;
                }

                $total = $price * $qty;
                $tax = round($total * 0.18, 2);
                $createdAt = $date->setTime(mt_rand(9, 19), mt_rand(0, 59));
                $orderId = DB::table('sales_orders')->insertGetId([
                    'order_number' => sprintf('SO-DEMO-NEW-%04d', ++$orderSeq),
                    'customer_id' => $customerIds[mt_rand(0, count($customerIds) - 1)],
                    'user_id' => $userId,
                    'status' => $daysAgo > 7 ? 'delivered' : ($daysAgo > 2 ? 'shipped' : 'confirmed'),
                    'order_date' => $date->toDateString(),
                    'total_amount' => $total,
                    'discount_amount' => 0,
                    'tax_amount' => $tax,
                    'grand_total' => $total + $tax,
                    'created_at' => $createdAt,
                    'updated_at' => $createdAt,
                ]);
                DB::table('sales_order_items')->insert([
                    'sales_order_id' => $orderId,
                    'product_id' => $product->id,
                    'warehouse_id' => $warehouseId,
                    'quantity' => $qty,
                    'unit_price' => $price,
                    'subtotal' => $total,
                    'created_at' => $createdAt,
                    'updated_at' => $createdAt,
                ]);
            }

            $stock = (int) round($base * mt_rand(10, 40));
            DB::table('stock_levels')->updateOrInsert(
                ['product_id' => $product->id, 'warehouse_id' => $warehouseId],
                [
                    'total_stock' => $stock,
                    'stock_reserved' => 0,
                    'current_stock' => $stock,
                    'stock_verified_on' => $now,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]
            );
        }

        return $ids;
    }

    /**
     * Current stock between ~3 and ~60 days of demand, so the forecast page shows
     * a mix of critical, warning and healthy products.
     */
    private function seedStock(array $products, int $warehouseId, $now): void
    {
        foreach ($products as $product) {
            $stock = (int) round($product['base'] * (1 + $product['trend']) * mt_rand(3, 60));
            DB::table('stock_levels')->updateOrInsert(
                ['product_id' => $product['id'], 'warehouse_id' => $warehouseId],
                [
                    'total_stock' => $stock,
                    'stock_reserved' => 0,
                    'current_stock' => $stock,
                    'stock_verified_on' => $now,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]
            );
        }
    }

    /**
     * Audit-log rows for the last LOG_DAYS days of sales and purchase-order receipts, as
     * StockService writes them in normal use. Built from the orders already seeded and
     * walked backwards from today's stock, so quantity_after of the newest row equals
     * current stock. Uses no random numbers, so the rest of the demo data is unchanged.
     */
    private function seedInventoryLogs(int $userId, CarbonImmutable $today): void
    {
        $since = $today->subDays(self::LOG_DAYS);

        $sales = DB::table('sales_order_items')
            ->join('sales_orders', 'sales_orders.id', '=', 'sales_order_items.sales_order_id')
            ->where('sales_orders.status', '!=', 'cancelled')
            ->where('sales_orders.created_at', '>=', $since)
            ->get(['sales_order_items.product_id', 'sales_order_items.quantity', 'sales_orders.order_number', 'sales_orders.created_at'])
            ->map(fn ($r) => ['product_id' => $r->product_id, 'type' => 'sale', 'change' => -(int) $r->quantity,
                'notes' => "Sales order {$r->order_number}", 'at' => $r->created_at]);

        $receipts = DB::table('purchase_order_items')
            ->join('purchase_orders', 'purchase_orders.id', '=', 'purchase_order_items.purchase_order_id')
            ->where('purchase_orders.status', 'received')
            ->where('purchase_orders.received_at', '>=', $since)
            ->get(['purchase_order_items.product_id', 'purchase_order_items.qty_received', 'purchase_orders.order_number', 'purchase_orders.received_at'])
            ->map(fn ($r) => ['product_id' => $r->product_id, 'type' => 'receipt', 'change' => (int) $r->qty_received,
                'notes' => "Received purchase order {$r->order_number}", 'at' => $r->received_at]);

        $stock = DB::table('stock_levels')->groupBy('product_id')
            ->selectRaw('product_id, SUM(current_stock) as qty')->pluck('qty', 'product_id');

        $rows = [];
        foreach ($sales->concat($receipts)->sortByDesc('at')->groupBy('product_id') as $productId => $events) {
            $after = (int) ($stock[$productId] ?? 0);
            foreach ($events as $e) {
                $before = $after - $e['change'];
                if ($before < 0) {
                    break; // seeded stock and history disagree further back; stop here
                }
                $rows[] = [
                    'product_id' => $productId,
                    'type' => $e['type'],
                    'quantity_change' => $e['change'],
                    'quantity_before' => $before,
                    'quantity_after' => $after,
                    'notes' => $e['notes'],
                    'user_id' => $userId,
                    'created_at' => $e['at'],
                    'updated_at' => $e['at'],
                ];
                $after = $before;
            }
        }

        foreach (array_chunk($rows, 500) as $chunk) {
            DB::table('inventory_logs')->insert($chunk);
        }
    }

    /** Standard normal random number (Box–Muller) from the seeded generator. */
    private function gaussian(): float
    {
        $u1 = max(mt_rand() / mt_getrandmax(), 1e-12);
        $u2 = mt_rand() / mt_getrandmax();

        return sqrt(-2 * log($u1)) * cos(2 * M_PI * $u2);
    }
}
