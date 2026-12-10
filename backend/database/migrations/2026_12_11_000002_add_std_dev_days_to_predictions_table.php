<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Lead-time predictions need a standard deviation (in days) for the safety
 * stock formula. Previously the report read it from confidence_upper, a column
 * meant for the upper bound of a demand forecast. This gives it its own column.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('predictions', function (Blueprint $table) {
            $table->float('std_dev_days')->nullable()->after('confidence_upper');
        });
    }

    public function down(): void
    {
        Schema::table('predictions', function (Blueprint $table) {
            $table->dropColumn('std_dev_days');
        });
    }
};
