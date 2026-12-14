<?php

use App\Models\Auth\Role;
use App\Models\Auth\User;
use App\Models\Inventory\Product;
use App\Models\Inventory\StockLevel;
use App\Models\Inventory\Warehouse;
use App\Models\Sales\Customer;
use App\Models\Sales\Invoice;
use App\Modules\Inventory\Services\StockService;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

beforeEach(function () {
    $role = Role::factory()->admin()->create();
    $this->actingAs(User::factory()->create(['role_id' => $role->id]));

    $this->customer = Customer::create(['name' => 'Test Customer', 'email' => 'customer@example.test']);
    $this->product = Product::factory()->create(['reorder_point' => 5]);
    $this->warehouse = Warehouse::factory()->create();

    app(StockService::class)->adjustStock($this->product->id, $this->warehouse->id, 50, 'receipt');
});

function stockOf(Product $product, Warehouse $warehouse): int
{
    return (int) StockLevel::where('product_id', $product->id)
        ->where('warehouse_id', $warehouse->id)
        ->value('current_stock');
}

/** Create a sales order through the API: 4 units at 25.00 = 100.00. */
function createOrder($test): int
{
    return $test->postJson('/api/sales/orders', [
        'customer_id' => $test->customer->id,
        'items' => [[
            'product_id' => $test->product->id,
            'warehouse_id' => $test->warehouse->id,
            'quantity' => 4,
            'unit_price' => 25,
        ]],
    ])->assertCreated()->json('id');
}

/** Create, confirm and invoice an order; returns [orderId, invoiceId]. */
function invoicedOrder($test): array
{
    $orderId = createOrder($test);
    $test->postJson("/api/sales/orders/{$orderId}/confirm")->assertOk();
    $invoiceId = $test->postJson("/api/sales/orders/{$orderId}/invoice")->assertSuccessful()->json('id');

    return [$orderId, $invoiceId];
}

function pay($test, int $invoiceId, float $amount)
{
    return $test->postJson("/api/sales/invoices/{$invoiceId}/payments", [
        'payment_method' => 'bank_transfer',
        'amount' => $amount,
    ]);
}

test('an order goes from pending to delivered and confirming deducts the stock', function () {
    $orderId = createOrder($this);
    expect(stockOf($this->product, $this->warehouse))->toBe(50);

    $this->postJson("/api/sales/orders/{$orderId}/confirm")->assertOk()->assertJsonPath('status', 'confirmed');
    expect(stockOf($this->product, $this->warehouse))->toBe(46);

    $this->postJson("/api/sales/orders/{$orderId}/ship")->assertOk()->assertJsonPath('status', 'shipped');
    $this->postJson("/api/sales/orders/{$orderId}/deliver")->assertOk()->assertJsonPath('status', 'delivered');
});

test('a pending order cannot be invoiced', function () {
    $orderId = createOrder($this);

    $this->postJson("/api/sales/orders/{$orderId}/invoice")->assertUnprocessable();

    expect(Invoice::count())->toBe(0);
});

test('payments update the balance and the invoice becomes paid', function () {
    [, $invoiceId] = invoicedOrder($this);

    pay($this, $invoiceId, 40)->assertOk()
        ->assertJsonPath('status', 'partially_paid');

    pay($this, $invoiceId, 60)->assertOk()
        ->assertJsonPath('status', 'paid');

    $invoice = Invoice::find($invoiceId);
    expect((float) $invoice->amount_paid)->toBe(100.0)
        ->and((float) $invoice->amount_due)->toBe(0.0);
});

test('a payment larger than the balance due is rejected', function () {
    [, $invoiceId] = invoicedOrder($this);
    pay($this, $invoiceId, 40)->assertOk();

    pay($this, $invoiceId, 100)->assertUnprocessable()->assertJsonValidationErrors('amount');

    $invoice = Invoice::find($invoiceId);
    expect((float) $invoice->amount_paid)->toBe(40.0)
        ->and($invoice->payments()->count())->toBe(1);
});

test('a paid invoice takes no more payments', function () {
    [, $invoiceId] = invoicedOrder($this);
    pay($this, $invoiceId, 100)->assertOk();

    pay($this, $invoiceId, 1)->assertUnprocessable()->assertJsonValidationErrors('amount');
});

test('cancelling a confirmed order puts the stock back and cancels its unpaid invoice', function () {
    [$orderId, $invoiceId] = invoicedOrder($this);
    expect(stockOf($this->product, $this->warehouse))->toBe(46);

    $this->postJson("/api/sales/orders/{$orderId}/cancel")->assertOk()->assertJsonPath('status', 'cancelled');

    expect(stockOf($this->product, $this->warehouse))->toBe(50)
        ->and(Invoice::find($invoiceId)->status->value)->toBe('cancelled');

    $this->assertDatabaseHas('inventory_logs', [
        'product_id' => $this->product->id,
        'type' => 'return',
        'quantity_change' => 4,
    ]);
});

test('cancelling a pending order does not change stock', function () {
    $orderId = createOrder($this);

    $this->postJson("/api/sales/orders/{$orderId}/cancel")->assertOk();

    expect(stockOf($this->product, $this->warehouse))->toBe(50);
});

test('an order whose invoice has payments cannot be cancelled', function () {
    [$orderId, $invoiceId] = invoicedOrder($this);
    pay($this, $invoiceId, 10)->assertOk();

    $this->postJson("/api/sales/orders/{$orderId}/cancel")->assertUnprocessable();

    expect(stockOf($this->product, $this->warehouse))->toBe(46);
});

test('an invoice can be downloaded as a PDF', function () {
    [, $invoiceId] = invoicedOrder($this);
    pay($this, $invoiceId, 40)->assertOk();

    $response = $this->get("/api/sales/invoices/{$invoiceId}/export")->assertOk();

    expect(substr($response->getContent(), 0, 5))->toBe('%PDF-');
});

test('order stats count every order by status, not just one page', function () {
    $confirmed = createOrder($this);
    $this->postJson("/api/sales/orders/{$confirmed}/confirm")->assertOk();
    createOrder($this);
    createOrder($this);

    $this->getJson('/api/sales/orders/stats')->assertOk()
        ->assertJson(['total' => 3, 'pending' => 2, 'confirmed' => 1, 'cancelled' => 0]);
});

test('the customer list reports active and inactive totals', function () {
    Customer::create(['name' => 'Dormant Customer', 'email' => 'dormant@example.test', 'is_active' => false]);

    $this->getJson('/api/sales/customers?per_page=1')->assertOk()
        ->assertJson(['total' => 2, 'active_total' => 1, 'inactive_total' => 1]);
});
