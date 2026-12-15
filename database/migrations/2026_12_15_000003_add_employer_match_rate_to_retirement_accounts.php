<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The employer match becomes a rate on what you contribute, up to a cap.
 *
 * employer_match_monthly keeps its name and its figure and now means the cap:
 * the most the employer adds in a month. The rate is new, and existing rows
 * get 100% — dollar for dollar up to that cap — which leaves every projection
 * unchanged wherever the account already contributes at least the match it
 * states, and stops assuming the full match below that. See the match rule
 * in docs/retirement-rules.md.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('retirement_accounts', function (Blueprint $table) {
            $table->decimal('employer_match_rate_pct', 6, 2)->default(100)->after('monthly_contribution');
        });
    }

    public function down(): void
    {
        Schema::table('retirement_accounts', function (Blueprint $table) {
            $table->dropColumn('employer_match_rate_pct');
        });
    }
};
