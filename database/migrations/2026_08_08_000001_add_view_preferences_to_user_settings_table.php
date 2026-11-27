<?php

use App\Enums\BudgetAmountDisplay;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('user_settings', function (Blueprint $table) {
            // Per-view display state, keyed by App\Support\ViewPreference::KEYS —
            // one column for every present and future page toggle, so adding one
            // costs a registry line rather than a migration.
            //
            // Nullable with no default: the registry supplies every default, so a
            // user who has changed nothing stores nothing. Keep in step with
            // UserSetting::$attributes.
            $table->json('view_preferences')->nullable()->after('density');
        });

        // budget_amount_display was the first per-view preference and got a column
        // of its own the day before this registry existed. Fold it in rather than
        // leave one toggle answering to a different mechanism than the rest.
        //
        // Guarded because the column shipped after v0.1.0/v0.1.1 and no tag
        // contains it: production has never had it, while the test environment
        // (which runs sha-* images off master) has. Both must end up here.
        if (! Schema::hasColumn('user_settings', 'budget_amount_display')) {
            return;
        }

        // Defaults are not written — an absent key already reads as the default,
        // and storing it would fill the column with noise on day one.
        DB::table('user_settings')
            ->where('budget_amount_display', '!=', BudgetAmountDisplay::Annual->value)
            ->update(['view_preferences' => json_encode(
                ['budget.amount_display' => BudgetAmountDisplay::Monthly->value]
            )]);

        Schema::table('user_settings', function (Blueprint $table) {
            $table->dropColumn('budget_amount_display');
        });
    }

    public function down(): void
    {
        Schema::table('user_settings', function (Blueprint $table) {
            $table->string('budget_amount_display', 16)->default('annual')->after('cash_flow_terms');
        });

        foreach (DB::table('user_settings')->select('id', 'view_preferences')->cursor() as $row) {
            $stored = json_decode($row->view_preferences ?? '{}', true) ?: [];
            $value = $stored['budget.amount_display'] ?? null;

            if ($value !== null && BudgetAmountDisplay::tryFrom($value) !== null) {
                DB::table('user_settings')->where('id', $row->id)
                    ->update(['budget_amount_display' => $value]);
            }
        }

        Schema::table('user_settings', function (Blueprint $table) {
            $table->dropColumn('view_preferences');
        });
    }
};
