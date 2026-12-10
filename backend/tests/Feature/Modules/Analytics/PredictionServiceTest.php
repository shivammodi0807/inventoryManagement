<?php

use App\Models\Auth\Role;
use App\Models\Auth\User;
use App\Models\Inventory\Product;
use App\Models\Inventory\Warehouse;
use App\Models\Supplier\Supplier;
use App\Modules\Analytics\Services\PredictionService;
use App\Modules\Analytics\Services\ReportService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

uses(RefreshDatabase::class);

beforeEach(function () {
    $role = Role::factory()->admin()->create();
    $this->user = User::factory()->create(['role_id' => $role->id]);
    $this->product = Product::factory()->create(['user_id' => $this->user->id]);
    $this->warehouse = Warehouse::factory()->create();
    $this->service = new PredictionService;
});

/** A fake /predict response: $days rows of $units per day, starting today. */
function fakePredictions(int $productId, int $units = 4, int $days = 30): array
{
    return [
        'product_id' => $productId,
        'model' => 'prophet',
        'predictions' => collect(range(0, $days - 1))->map(fn ($i) => [
            'date' => now()->addDays($i)->toDateString(),
            'demand' => $units,
            'lower' => $units - 1,
            'upper' => $units + 2,
        ])->all(),
    ];
}

/** Put 30 days of existing AI predictions in the database, as an earlier sync would have. */
function storeDemandPredictions(int $productId): void
{
    DB::table('predictions')->insert(collect(fakePredictions($productId)['predictions'])->map(fn ($p) => [
        'product_id' => $productId,
        'type' => 'demand',
        'target_date' => $p['date'],
        'predicted_value' => $p['demand'],
        'model_used' => 'prophet',
        'created_at' => now(),
        'updated_at' => now(),
    ])->all());
}

/** Insert one sales order for the product, $daysAgo days back. */
function sellProduct(int $productId, int $userId, int $warehouseId, int $quantity, int $daysAgo, string $status = 'delivered'): void
{
    $customerId = DB::table('customers')->insertGetId(['name' => 'Test Customer', 'created_at' => now(), 'updated_at' => now()]);
    $orderId = DB::table('sales_orders')->insertGetId([
        'order_number' => 'SO-TEST-'.uniqid(),
        'customer_id' => $customerId,
        'user_id' => $userId,
        'status' => $status,
        'order_date' => now()->subDays($daysAgo)->toDateString(),
        'total_amount' => 10 * $quantity,
        'grand_total' => 10 * $quantity,
        'created_at' => now(),
        'updated_at' => now(),
    ]);
    DB::table('sales_order_items')->insert([
        'sales_order_id' => $orderId,
        'product_id' => $productId,
        'warehouse_id' => $warehouseId,
        'quantity' => $quantity,
        'unit_price' => 10,
        'subtotal' => 10 * $quantity,
        'created_at' => now(),
        'updated_at' => now(),
    ]);
}

function forecastFor(int $productId): array
{
    return collect((new ReportService)->getInventoryForecast())->firstWhere('id', $productId);
}

test('successful sync stores 30 demand predictions and replaces old ones', function () {
    DB::table('predictions')->insert([
        'product_id' => $this->product->id, 'type' => 'demand', 'target_date' => now()->addDay()->toDateString(),
        'predicted_value' => 99, 'model_used' => 'prophet', 'created_at' => now(), 'updated_at' => now(),
    ]);
    Http::fake(['*/predict' => Http::response(fakePredictions($this->product->id, units: 4))]);

    $synced = $this->service->syncPredictions($this->product->id);

    expect($synced)->toBeTrue();
    $rows = DB::table('predictions')->where('product_id', $this->product->id)->where('type', 'demand')->get();
    expect($rows)->toHaveCount(30)
        ->and($rows->pluck('predicted_value')->unique()->values()->all())->toBe([4.0])
        ->and($rows->first()->confidence_lower)->toEqual(3)
        ->and($rows->first()->confidence_upper)->toEqual(6);
    Http::assertSent(fn ($request) => str_ends_with($request->url(), '/predict')
        && $request['product_id'] === $this->product->id
        && $request['horizon_days'] === 30);
});

test('lead time sync stores predicted days and standard deviation in std_dev_days', function () {
    $supplier = Supplier::factory()->create();
    Http::fake(['*/predict/lead-time' => Http::response([
        'supplier_id' => $supplier->id,
        'predicted_lead_time_days' => 8.5,
        'std_dev_days' => 2.25,
        'model' => 'random_forest',
    ])]);

    expect($this->service->syncLeadTimePrediction($supplier->id))->toBeTrue();

    $row = DB::table('predictions')->where('supplier_id', $supplier->id)->where('type', 'lead_time')->sole();
    expect($row->predicted_value)->toEqual(8.5)
        ->and($row->std_dev_days)->toEqual(2.25)
        ->and($row->confidence_upper)->toBeNull()
        ->and($row->model_used)->toBe('random_forest');
});

test('ML service down: calls return false without throwing and keep existing predictions', function () {
    storeDemandPredictions($this->product->id);
    Http::fake(fn () => Http::failedConnection());

    expect($this->service->trainDemandModel($this->product->id))->toBeFalse()
        ->and($this->service->syncPredictions($this->product->id))->toBeFalse()
        ->and($this->service->syncLeadTimePrediction(1))->toBeFalse()
        ->and(DB::table('predictions')->where('product_id', $this->product->id)->count())->toBe(30);
});

test('product without a trained model (404) has its old predictions removed', function () {
    storeDemandPredictions($this->product->id);
    Http::fake(['*/predict' => Http::response(['detail' => 'Model for product not found. Train first.'], 404)]);

    expect($this->service->syncPredictions($this->product->id))->toBeFalse()
        ->and(DB::table('predictions')->where('product_id', $this->product->id)->count())->toBe(0);
});

test('forecast falls back to 30-day sales velocity when the ML service is down', function () {
    // 60 units in the last 30 days = 2 per day. The cancelled order must be ignored.
    sellProduct($this->product->id, $this->user->id, $this->warehouse->id, 30, daysAgo: 5);
    sellProduct($this->product->id, $this->user->id, $this->warehouse->id, 30, daysAgo: 20);
    sellProduct($this->product->id, $this->user->id, $this->warehouse->id, 500, daysAgo: 3, status: 'cancelled');
    Http::fake(fn () => Http::failedConnection());

    $this->service->syncPredictions($this->product->id);
    $forecast = forecastFor($this->product->id);

    expect($forecast['forecast_method'])->toBe('sales_average')
        ->and($forecast['daily_velocity'])->toEqual(2)
        ->and($forecast['predicted_demand_30d'])->toBe(60)
        ->and($forecast['chart_data'])->toBe([]);
});

test('forecast uses the AI model when fresh predictions exist', function () {
    sellProduct($this->product->id, $this->user->id, $this->warehouse->id, 60, daysAgo: 5);
    Http::fake(['*/predict' => Http::response(fakePredictions($this->product->id, units: 4))]);

    $this->service->syncPredictions($this->product->id);
    $forecast = forecastFor($this->product->id);

    expect($forecast['forecast_method'])->toBe('ai_model')
        ->and($forecast['predicted_demand_30d'])->toBe(120)
        ->and($forecast['chart_data'])->toHaveCount(30);
});

test('forecast ignores AI predictions older than 48 hours', function () {
    sellProduct($this->product->id, $this->user->id, $this->warehouse->id, 60, daysAgo: 5);
    Http::fake(['*/predict' => Http::response(fakePredictions($this->product->id, units: 4))]);
    $this->service->syncPredictions($this->product->id);
    DB::table('predictions')->update(['created_at' => now()->subHours(ReportService::AI_PREDICTION_MAX_AGE_HOURS + 1)]);

    expect(forecastFor($this->product->id)['forecast_method'])->toBe('sales_average');
});

test('forecast safety stock uses demand variation and the default lead time', function () {
    // 6 units on each of the last 10 days, nothing on the other 20 of the 30-day window.
    foreach (range(1, 10) as $daysAgo) {
        sellProduct($this->product->id, $this->user->id, $this->warehouse->id, 6, daysAgo: $daysAgo);
    }
    // Cancelled orders don't count as demand.
    sellProduct($this->product->id, $this->user->id, $this->warehouse->id, 500, daysAgo: 4, status: 'cancelled');

    $forecast = forecastFor($this->product->id);

    // No AI predictions, so d = 30-day sales average = 60 / 30 = 2 units/day.
    // σd (sample std dev of the 30 daily values: ten 6s, twenty 0s, mean 2):
    //   Σ(x − 2)² = 10×16 + 20×4 = 240;  σd² = 240 / 29 = 8.2759;  σd = 2.8768
    // No lead-time prediction, so LT = 7 and σLT = 2 (defaults).
    // SS = 1.65 × √(7 × 8.2759 + 2² × 2²) = 1.65 × √73.931 = 1.65 × 8.5983 = 14.19 → ceil = 15
    // Reorder point = LT × d + SS = 7 × 2 + 15 = 29
    expect($forecast['forecast_method'])->toBe('sales_average')
        ->and($forecast['ai_safety_stock'])->toBe(15)
        ->and($forecast['ai_reorder_point'])->toBe(29)
        ->and($forecast['safety_stock_inputs'])->toEqual([
            'avg_daily_demand' => 2.0,
            'demand_std_dev' => round(sqrt(240 / 29), 4),
            'lead_time_days' => 7.0,
            'lead_time_std_dev_days' => 2.0,
        ]);
});
