<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Fork: unit prices and costs with up to four decimals. Money stays whole cents;
     * these sidecars hold "cents with fractions" (1.25 = 0.0125 a unit) and are set
     * only when a price really has sub-cent places, so existing rows and readers
     * are untouched.
     */
    public function up(): void
    {
        Schema::table('bill_lines', function (Blueprint $table) {
            $table->decimal('unit_price_cents_precise', 24, 6)->nullable()->after('unit_price_cents');
        });

        Schema::table('stock_movements', function (Blueprint $table) {
            $table->decimal('unit_cost_cents_precise', 24, 6)->nullable()->after('unit_cost_cents');
        });

        Schema::table('stock_layers', function (Blueprint $table) {
            $table->decimal('unit_cost_cents_precise', 24, 6)->nullable()->after('unit_cost_cents');
        });

        Schema::table('items', function (Blueprint $table) {
            $table->decimal('unit_cost_cents_precise_cached', 24, 6)->nullable()->after('unit_cost_cents_cached');
        });
    }

    public function down(): void
    {
        Schema::table('bill_lines', fn (Blueprint $t) => $t->dropColumn('unit_price_cents_precise'));
        Schema::table('stock_movements', fn (Blueprint $t) => $t->dropColumn('unit_cost_cents_precise'));
        Schema::table('stock_layers', fn (Blueprint $t) => $t->dropColumn('unit_cost_cents_precise'));
        Schema::table('items', fn (Blueprint $t) => $t->dropColumn('unit_cost_cents_precise_cached'));
    }
};
