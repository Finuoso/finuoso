<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('user_settings', function (Blueprint $table) {
            // Display-only preference for the Budget Planner page; budgets.amount
            // itself is always annual. Keep in step with UserSetting::$attributes.
            $table->string('budget_amount_display', 16)->default('annual')->after('cash_flow_terms');
        });
    }

    public function down(): void
    {
        Schema::table('user_settings', function (Blueprint $table) {
            $table->dropColumn('budget_amount_display');
        });
    }
};
