<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * What a plan's premium figures are stated per (App\Enums\HealthPremiumPeriod):
 * per paycheck, as every plan was until now — which the default keeps them —
 * or per month, as many employer cost sheets publish them.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('health_plans', function (Blueprint $table) {
            $table->string('premium_period', 16)->default('paycheck')->after('spousal_surcharge_per_period');
        });
    }

    public function down(): void
    {
        Schema::table('health_plans', function (Blueprint $table) {
            $table->dropColumn('premium_period');
        });
    }
};
