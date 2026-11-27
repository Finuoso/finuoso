<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * What `applied_at` alone cannot say: whether the strategy still describes
     * what was actually written.
     *
     * Editing an applied strategy never touched `applied_at`, so the "Applied"
     * badge kept claiming a match no matter how far the strategy had since
     * diverged — including a full rename. The fix is not a live comparison
     * against the accounts: a preset's mix is resolved from the glide path at
     * the strategy's horizon, which moves every month with zero edits, so
     * diffing against live account state would flag drift for everyone,
     * constantly, for reasons that have nothing to do with editing. Instead
     * this freezes the strategy's own applied fields — the exact ones
     * RetirementStrategyApplier writes onto the accounts and the plan — at the
     * moment they were written, so `RetirementStrategy::driftedSinceApplied()`
     * only has to ask "does the strategy still say what it said when applied".
     *
     * Deliberately excludes `name` and `note` (identity/metadata, never
     * written anywhere and not what "matches" means) and the post-retirement
     * fields (`post_retirement_return_pct`, `post_retirement_allocation`) —
     * `retirement_accounts` has no post-retirement columns at all, so the
     * applier never writes them and there is nothing for them to match.
     */
    public function up(): void
    {
        Schema::table('retirement_strategies', function (Blueprint $table) {
            $table->json('applied_snapshot')->nullable()->after('applied_at');
        });
    }

    public function down(): void
    {
        Schema::table('retirement_strategies', function (Blueprint $table) {
            $table->dropColumn('applied_snapshot');
        });
    }
};
