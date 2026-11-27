<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * An account can say what it actually holds, and the return stops being the
 * only thing it can say.
 *
 * `allocation` is a stocks/bonds/cash split as JSON, read through
 * App\Support\PortfolioAllocation. `expected_return_pct` becomes nullable, and
 * **null means "derive it from the allocation"** — the same shape
 * retirement_plans.target_amount and retirement_spend_monthly already use on
 * their table, and for the same reason: null is the provenance, so no second
 * column has to record which of the two the user meant.
 *
 * **Existing rows are deliberately left exactly as they are.** This is the one
 * place this migration diverges from the target-amount one it otherwise copies,
 * which cleared every value because those values were a form default nobody had
 * ever revised. These are not: a typed return is the only investment fact this
 * app has ever asked for, so every stored figure is one somebody entered on
 * purpose. Clearing them would silently re-rate every projection in the app.
 * They stay, as overrides, until their owner states a mix instead.
 *
 * The consequence to know about: an account carrying both a rate and an
 * allocation lets the rate win, and that asymmetry is what makes this migration
 * a no-op for existing users. The rule is enforced in
 * RetirementAccount::resolvedReturn(), which is the only place either column is
 * read.
 *
 * JSON rather than three decimal columns, following spend_derivation and
 * debt_accounts' charge derivation: a fourth asset class later then needs no
 * migration, and PortfolioAllocation::fromArray() is already read-tolerant of a
 * blob written by an older release.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('retirement_accounts', function (Blueprint $table) {
            $table->json('allocation')->nullable()->after('expected_return_pct');
        });

        Schema::table('retirement_accounts', function (Blueprint $table) {
            $table->decimal('expected_return_pct', 7, 4)->nullable()->default(null)->change();
        });
    }

    /**
     * Down restores the constraint and the old default. A derived account has no
     * stored rate to fall back on, so it takes the default the form used to
     * ship — which is exactly what it would have held had it never stated a mix.
     */
    public function down(): void
    {
        DB::table('retirement_accounts')->whereNull('expected_return_pct')->update(['expected_return_pct' => 7]);

        Schema::table('retirement_accounts', function (Blueprint $table) {
            $table->decimal('expected_return_pct', 7, 4)->nullable(false)->default(0)->change();
        });

        Schema::table('retirement_accounts', function (Blueprint $table) {
            $table->dropColumn('allocation');
        });
    }
};
