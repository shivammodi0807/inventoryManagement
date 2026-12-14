<?php

use App\Models\Auth\Role;
use App\Models\Auth\User;
use App\Models\Inventory\Product;
use App\Models\Inventory\Warehouse;
use App\Models\Purchase\PurchaseOrder;
use App\Models\Purchase\PurchaseOrderItem;
use App\Models\Supplier\Supplier;
use App\Modules\Inventory\Services\StockService;
use App\Modules\PurchaseOrder\Enums\PurchaseOrderStatus;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

beforeEach(function () {
    $role = Role::factory()->admin()->create();
    $this->actingAs(User::factory()->create(['role_id' => $role->id]));

    // One supplier with a fully received, on-time order; one with no orders at all.
    $this->measured = Supplier::factory()->create(['name' => 'Measured Supplier']);
    $this->unmeasured = Supplier::factory()->create(['name' => 'New Supplier']);

    $product = Product::factory()->create(['reorder_point' => 5]);
    $po = PurchaseOrder::factory()->create([
        'supplier_id' => $this->measured->id,
        'status' => PurchaseOrderStatus::Received->value,
        'order_date' => now()->subDays(6)->toDateString(),
        'exp_delivery' => now()->toDateString(),
        'received_at' => now()->subDay(),
    ]);
    PurchaseOrderItem::factory()->create([
        'purchase_order_id' => $po->id,
        'product_id' => $product->id,
        'qty_ordered' => 10,
        'qty_received' => 10,
    ]);

    app(StockService::class)->adjustStock($product->id, Warehouse::factory()->create()->id, 10, 'receipt');
});

test('supplier performance rates on a 0-5 scale and leaves suppliers without orders unscored', function () {
    $response = $this->getJson('/api/reports/supplier-performance')->assertOk();

    $suppliers = collect($response->json('suppliers'))->keyBy('name');

    expect($suppliers['Measured Supplier']['on_time_rate'])->toEqual(100)
        ->and($suppliers['Measured Supplier']['rating'])->toEqual(5)
        ->and($suppliers['New Supplier']['on_time_rate'])->toBeNull()
        ->and($suppliers['New Supplier']['rating'])->toBeNull()
        ->and($suppliers['New Supplier']['status'])->toBe('no_data');

    // Only measured suppliers count towards rankings and averages.
    expect($response->json('top_performers'))->toHaveCount(1)
        ->and($response->json('summary.avg_lead_time'))->toEqual(5);
});

test('every report export returns a PDF', function (string $report) {
    $response = $this->get("/api/reports/export/{$report}")->assertOk();

    expect($response->headers->get('content-type'))->toContain('application/pdf')
        ->and(substr($response->getContent(), 0, 5))->toBe('%PDF-');
})->with([
    'inventory-valuation',
    'sales-performance',
    'low-stock',
    'audit-logs',
    'supplier-performance',
]);
