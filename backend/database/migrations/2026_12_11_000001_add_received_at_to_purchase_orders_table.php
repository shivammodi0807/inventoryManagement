<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Records the actual delivery moment of a purchase order.
 *
 * Until now the only dates on a PO were order_date and exp_delivery (expected).
 * The supplier lead-time model needs the *actual* delivery date, so we store it
 * explicitly when the last item of the order is received.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('purchase_orders', function (Blueprint $table) {
            $table->timestamp('received_at')->nullable()->after('exp_delivery');
        });

        // Backfill: for orders already fully received, updated_at is the best
        // available approximation of when they were received.
        DB::table('purchase_orders')
            ->where('status', 'received')
            ->whereNull('received_at')
            ->update(['received_at' => DB::raw('updated_at')]);
    }

    public function down(): void
    {
        Schema::table('purchase_orders', function (Blueprint $table) {
            $table->dropColumn('received_at');
        });
    }
};
