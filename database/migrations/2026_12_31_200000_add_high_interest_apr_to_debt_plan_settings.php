<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The reader's own high-interest rate. Null until they set one, which reads as
 * the APR limit they already saved, or 8% (DebtPlanSetting::highInterestApr(),
 * the finished-payments rule in docs/debt-rules.md).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('debt_plan_settings', function (Blueprint $table) {
            $table->decimal('high_interest_apr', 7, 4)->nullable()->after('min_cascade_apr');
        });
    }

    public function down(): void
    {
        Schema::table('debt_plan_settings', fn (Blueprint $table) => $table->dropColumn('high_interest_apr'));
    }
};
