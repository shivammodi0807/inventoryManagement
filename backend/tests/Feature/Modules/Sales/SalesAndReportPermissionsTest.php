<?php

use App\Models\Auth\Role;
use App\Models\Auth\User;
use App\Models\Inventory\Product;
use App\Models\Inventory\Warehouse;
use App\Models\Sales\Customer;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RolePermissionSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

beforeEach(function () {
    // The real role/permission matrix, as the production seeders build it.
    $this->seed([RoleSeeder::class, PermissionSeeder::class, RolePermissionSeeder::class]);

    $userWithRole = fn (string $role) => User::factory()->create([
        'role_id' => Role::where('name', $role)->firstOrFail()->id,
        'is_active' => true,
    ]);
    $this->manager = $userWithRole('Manager');
    $this->staff = $userWithRole('Staff');
    $this->guest = $userWithRole('Guest');

    $this->customer = Customer::create(['name' => 'Test Customer', 'email' => 'customer@example.test']);
    $this->orderPayload = [
        'customer_id' => $this->customer->id,
        'items' => [[
            'product_id' => Product::factory()->create()->id,
            'warehouse_id' => Warehouse::factory()->create()->id,
            'quantity' => 1,
            'unit_price' => 10,
        ]],
    ];
});

test('a guest cannot see or change sales data', function () {
    $this->actingAs($this->guest);

    $this->getJson('/api/sales/orders')->assertForbidden();
    $this->getJson('/api/sales/customers')->assertForbidden();
    $this->getJson('/api/sales/invoices')->assertForbidden();
    $this->postJson('/api/sales/orders', $this->orderPayload)->assertForbidden();
});

test('staff can view sales but not create or change orders', function () {
    $this->actingAs($this->staff);

    $this->getJson('/api/sales/orders')->assertOk();
    $this->getJson('/api/sales/customers')->assertOk();
    $this->postJson('/api/sales/orders', $this->orderPayload)->assertForbidden();
    $this->postJson('/api/sales/customers', ['name' => 'X', 'email' => 'x@example.test'])->assertForbidden();
});

test('a manager can create and confirm a sales order but not delete customers', function () {
    $this->actingAs($this->manager);

    $orderId = $this->postJson('/api/sales/orders', $this->orderPayload)->assertCreated()->json('id');
    $this->postJson("/api/sales/orders/{$orderId}/cancel")->assertOk();
    $this->deleteJson("/api/sales/customers/{$this->customer->id}")->assertForbidden();
});

test('reports need the view report permission', function () {
    $this->actingAs($this->staff)->getJson('/api/reports/inventory-valuation')->assertForbidden();
    $this->actingAs($this->guest)->get('/api/reports/export/low-stock')->assertForbidden();
    $this->actingAs($this->manager)->getJson('/api/reports/inventory-valuation')->assertOk();
});
