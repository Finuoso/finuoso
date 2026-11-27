<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * These were all decimal(5,2) (2 decimal places), too coarse for rates
     * like a 3.125% mortgage APR. Widened to decimal(7,4) across the board
     * so every rate-style field in the app takes the same precision.
     */
    public function up(): void
    {
        Schema::table('debt_accounts', function (Blueprint $table) {
            $table->decimal('apr_pct', 7, 4)->change();
            $table->decimal('promo_apr_pct', 7, 4)->nullable()->change();
        });

        Schema::table('debt_plan_settings', function (Blueprint $table) {
            $table->decimal('min_cascade_apr', 7, 4)->default(0)->change();
        });

        Schema::table('insurance_line_items', function (Blueprint $table) {
            $table->decimal('growth_pct', 7, 4)->default(0)->change();
            $table->decimal('apr_pct', 7, 4)->nullable()->change();
        });

        Schema::table('insurance_policies', function (Blueprint $table) {
            $table->decimal('annual_increase_pct', 7, 4)->nullable()->change();
        });

        Schema::table('retirement_accounts', function (Blueprint $table) {
            $table->decimal('expected_return_pct', 7, 4)->default(0)->change();
        });
    }

    public function down(): void
    {
        Schema::table('debt_accounts', function (Blueprint $table) {
            $table->decimal('apr_pct', 5, 2)->change();
            $table->decimal('promo_apr_pct', 5, 2)->nullable()->change();
        });

        Schema::table('debt_plan_settings', function (Blueprint $table) {
            $table->decimal('min_cascade_apr', 5, 2)->default(0)->change();
        });

        Schema::table('insurance_line_items', function (Blueprint $table) {
            $table->decimal('growth_pct', 5, 2)->default(0)->change();
            $table->decimal('apr_pct', 5, 2)->nullable()->change();
        });

        Schema::table('insurance_policies', function (Blueprint $table) {
            $table->decimal('annual_increase_pct', 5, 2)->nullable()->change();
        });

        Schema::table('retirement_accounts', function (Blueprint $table) {
            $table->decimal('expected_return_pct', 5, 2)->default(0)->change();
        });
    }
};
