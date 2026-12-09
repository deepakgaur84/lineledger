<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Fork: a bank rule may split a matching line across several accounts, each
     * a percentage of the bank amount (e.g. interest paid net of tax:
     * 150% interest income, -50% withholding tax). Shape: [{account_id, percent}].
     */
    public function up(): void
    {
        Schema::table('bank_rules', function (Blueprint $table) {
            $table->json('action_splits')->nullable()->after('action_contact_id');
        });
    }

    public function down(): void
    {
        Schema::table('bank_rules', function (Blueprint $table) {
            $table->dropColumn('action_splits');
        });
    }
};
