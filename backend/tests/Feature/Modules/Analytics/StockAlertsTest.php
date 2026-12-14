<?php

use App\Models\Auth\Role;
use App\Models\Auth\User;
use App\Models\Inventory\Product;
use App\Models\Inventory\Warehouse;
use App\Modules\Analytics\Services\DashboardService;
use App\Modules\Notification\Notifications\ForecastedStockoutNotification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;

uses(RefreshDatabase::class);

/**
 * Three products, with no AI predictions so the forecast uses the 30-day sales average:
 *  - "soon":    sold 30 units (1/day), 5 in stock  → at/below reorder point, runs out in 5 days
 *  - "empty":   no sales, 0 in stock               → out of stock
 *  - "healthy": sold 30 units, 1000 in stock       → healthy
 */
beforeEach(function () {
    $this->admin = User::factory()->create(['role_id' => Role::factory()->admin()->create()->id]);
    $this->warehouse = Warehouse::factory()->create();
    $this->customerId = DB::table('customers')->insertGetId(['name' => 'Alert Test Customer', 'created_at' => now(), 'updated_at' => now()]);

    $make = function (int $stock, int $sold) {
        $product = Product::factory()->create(['user_id' => $this->admin->id]);
        DB::table('stock_levels')->insert([
            'product_id' => $product->id, 'warehouse_id' => $this->warehouse->id, 'total_stock' => $stock,
            'stock_reserved' => 0, 'current_stock' => $stock, 'stock_verified_on' => now(), 'created_at' => now(), 'updated_at' => now(),
        ]);
        if ($sold > 0) {
            $orderId = DB::table('sales_orders')->insertGetId([
                'order_number' => 'SO-ALERT-'.$product->id, 'customer_id' => $this->customerId, 'user_id' => $this->admin->id,
                'status' => 'delivered', 'order_date' => now()->subDays(5)->toDateString(),
                'total_amount' => $sold, 'grand_total' => $sold, 'created_at' => now(), 'updated_at' => now(),
            ]);
            DB::table('sales_order_items')->insert([
                'sales_order_id' => $orderId, 'product_id' => $product->id, 'warehouse_id' => $this->warehouse->id,
                'quantity' => $sold, 'unit_price' => 1, 'subtotal' => $sold, 'created_at' => now(), 'updated_at' => now(),
            ]);
        }

        return $product;
    };

    $this->soon = $make(5, 30);
    $this->empty = $make(0, 0);
    $this->healthy = $make(1000, 30);
});

test('dashboard stock alerts use the forecast reorder point and stock-out days', function () {
    $stats = (new DashboardService)->getDashboardStats();

    expect($stats['kpis']['low_stock_count'])->toBe(2)
        ->and($stats['kpis']['stock_out_soon'])->toBe(1);

    $items = collect($stats['widgets']['low_stock_items'])->keyBy('id');
    expect($items->keys()->sort()->values()->all())->toBe(collect([$this->soon->id, $this->empty->id])->sort()->values()->all())
        ->and($items[$this->soon->id]['total_stock'])->toBe(5)
        ->and($items[$this->soon->id]['reorder_point'])->toBeGreaterThanOrEqual(7);
});

test('check-forecasts alerts on products at or below the reorder point, including out of stock', function () {
    Notification::fake();

    $this->artisan('inventory:check-forecasts')->assertSuccessful();

    $sent = collect();
    Notification::assertSentTo($this->admin, ForecastedStockoutNotification::class, function ($n) use ($sent) {
        $sent->push($n);

        return true;
    });

    $byProduct = $sent->keyBy('productId');
    expect($byProduct->keys()->sort()->values()->all())->toBe(collect([$this->soon->id, $this->empty->id])->sort()->values()->all())
        ->and($byProduct[$this->empty->id]->toArray($this->admin)['title'])->toStartWith('Out of Stock:')
        ->and($byProduct[$this->soon->id]->toArray($this->admin)['title'])->toStartWith('Upcoming Stock-out:');
});

test('the product list uses the same forecast status as the dashboard', function () {
    // A manual reorder point that would call "soon" overstocked, to show the forecast wins.
    $this->soon->update(['reorder_point' => 1]);
    $this->actingAs($this->admin);

    $statuses = collect($this->getJson('/api/products?per_page=50')->assertOk()->json('data'))
        ->pluck('stock_status', 'id');

    expect($statuses[$this->soon->id])->toBe('critical')
        ->and($statuses[$this->empty->id])->toBe('critical')
        ->and($statuses[$this->healthy->id])->toBe('overstock');

    $this->getJson('/api/products/stats')->assertOk()
        ->assertJson(['total' => 3, 'critical' => 2, 'low' => 0, 'normal' => 1, 'out_of_stock' => 1]);

    $critical = collect($this->getJson('/api/products?stock_status=critical')->json('data'))->pluck('id')->sort()->values();
    expect($critical->all())->toBe(collect([$this->soon->id, $this->empty->id])->sort()->values()->all());
});

test('a product without a forecast is judged by its manual reorder point', function () {
    // No sales and no prediction, so there is nothing to forecast from.
    $unsold = Product::factory()->create(['user_id' => $this->admin->id, 'reorder_point' => 10]);
    DB::table('stock_levels')->insert([
        'product_id' => $unsold->id, 'warehouse_id' => $this->warehouse->id, 'total_stock' => 8,
        'stock_reserved' => 0, 'current_stock' => 8, 'stock_verified_on' => now(), 'created_at' => now(), 'updated_at' => now(),
    ]);
    $this->actingAs($this->admin);

    $this->getJson("/api/products/{$unsold->id}")->assertOk()->assertJsonPath('stock_status', 'low');
    $this->getJson('/api/products/stats')->assertOk()->assertJson(['total' => 4, 'low' => 1]);
    expect(collect($this->getJson('/api/products?stock_status=low')->json('data'))->pluck('id')->all())->toBe([$unsold->id]);
});
