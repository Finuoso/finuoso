<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * What the death benefit earns while the family draws it down, the rate the
 * needs projector discounts every recurring row by (the discounting rule in
 * docs/insurance-rules.md). 4% unless the user says otherwise, and filled in
 * for every existing scenario, so the need they see is today's value of the
 * years ahead from the first page load after the migration.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('insurance_scenarios', function (Blueprint $table) {
            $table->decimal('payout_return_pct', 5, 2)->default(4)->after('end_year');
        });
    }

    public function down(): void
    {
        Schema::table('insurance_scenarios', function (Blueprint $table) {
            $table->dropColumn('payout_return_pct');
        });
    }
};
