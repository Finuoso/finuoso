<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The per-person deductible inside family coverage, when a plan states one
 * apart from its self-only deductible — "$2,000 individual, $4,000 family with
 * an embedded $3,500 individual deductible for family coverage", which is how
 * an HSA plan meets the family HDHP minimum while keeping a lower self-only
 * figure. Null reads as the per-person deductible, as every plan did until now.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('health_plans', function (Blueprint $table) {
            $table->decimal('deductible_embedded_individual', 12, 2)->nullable()->after('deductible_embedded');
        });
    }

    public function down(): void
    {
        Schema::table('health_plans', function (Blueprint $table) {
            $table->dropColumn('deductible_embedded_individual');
        });
    }
};
