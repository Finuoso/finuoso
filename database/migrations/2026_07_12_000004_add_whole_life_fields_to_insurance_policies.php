<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Whole-life support: permanent policies have no end year, and their
     * coverage amount is locked in annually by the carrier — so we store
     * the year the entered amount was current (coverage_as_of_year) and an
     * expected annual increase rate to project the years after it.
     */
    public function up(): void
    {
        Schema::table('insurance_policies', function (Blueprint $table) {
            $table->string('type', 20)->default('term')->after('insured');
            $table->unsignedSmallInteger('end_year')->nullable()->change();
            $table->decimal('annual_increase_pct', 5)->nullable()->after('end_year');
            $table->unsignedSmallInteger('coverage_as_of_year')->nullable()->after('annual_increase_pct');
        });
    }

    public function down(): void
    {
        Schema::table('insurance_policies', function (Blueprint $table) {
            $table->dropColumn(['type', 'annual_increase_pct', 'coverage_as_of_year']);
            $table->unsignedSmallInteger('end_year')->nullable(false)->change();
        });
    }
};
