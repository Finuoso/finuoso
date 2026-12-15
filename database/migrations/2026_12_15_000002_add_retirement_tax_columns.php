<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The effective tax rate in retirement (15% unless the user sets it) and
 * which accounts it applies to. Every existing account is marked pre-tax,
 * since most 401(k)s and IRAs are, so the rate applies from the first load
 * after the migration; a Roth or taxable account is re-marked by the user.
 * See the retirement-tax rule in docs/retirement-rules.md.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('retirement_plans', function (Blueprint $table) {
            $table->decimal('retirement_tax_rate_pct', 5, 2)->default(15)->after('spend_growth_pct');
        });

        Schema::table('retirement_accounts', function (Blueprint $table) {
            $table->string('tax_treatment', 10)->default('pre_tax')->after('expected_return_pct');
        });
    }

    public function down(): void
    {
        Schema::table('retirement_plans', function (Blueprint $table) {
            $table->dropColumn('retirement_tax_rate_pct');
        });

        Schema::table('retirement_accounts', function (Blueprint $table) {
            $table->dropColumn('tax_treatment');
        });
    }
};
