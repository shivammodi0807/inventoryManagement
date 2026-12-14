<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Adds the "sales" permission (customers, sales orders, invoices, payments) to
 * databases that were seeded before it existed. Fresh installs get it from
 * PermissionSeeder / RolePermissionSeeder; this migration brings existing ones
 * to the same state: Admin all actions, Manager view/create/edit, Staff view.
 */
return new class extends Migration
{
    private const GRANTS = [
        'Admin' => ['view', 'create', 'edit', 'delete'],
        'Manager' => ['view', 'create', 'edit'],
        'Staff' => ['view'],
    ];

    public function up(): void
    {
        // A fresh database has no permissions yet; the seeders will add them.
        if (! DB::table('permissions')->exists()) {
            return;
        }

        $now = now();
        $ids = [];
        foreach (['view', 'create', 'edit', 'delete'] as $action) {
            DB::table('permissions')->insertOrIgnore([
                'action' => $action,
                'resource' => 'sales',
                'created_at' => $now,
                'updated_at' => $now,
            ]);
            $ids[$action] = DB::table('permissions')
                ->where(['action' => $action, 'resource' => 'sales'])
                ->value('id');
        }

        foreach (self::GRANTS as $roleName => $actions) {
            $roleId = DB::table('roles')->where('name', $roleName)->value('id');
            if (! $roleId) {
                continue;
            }
            foreach ($actions as $action) {
                DB::table('role_permission')->insertOrIgnore([
                    'role_id' => $roleId,
                    'permission_id' => $ids[$action],
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
            }
        }
    }

    public function down(): void
    {
        // role_permission rows go with them (cascade on delete).
        DB::table('permissions')->where('resource', 'sales')->delete();
    }
};
