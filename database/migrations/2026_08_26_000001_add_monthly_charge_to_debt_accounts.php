<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * What a card is still being charged each month while it is being paid down.
 *
 * `monthly_charge` is the only column the engine reads, and **null means not
 * modeled** — which is exactly today's behavior, so every existing debt is
 * untouched by this migration and every existing projection keeps its number.
 *
 * `charge_derivation` is the figure's working, in the shape retirement spend
 * already uses (retirement_plans.spend + spend_derivation): the ledger reading
 * the percentage was taken of, the percentage, which statistic produced it, the
 * months behind it, and when. It is what makes the figure revisable rather than
 * merely replaceable — see the charge-basis rule in docs/debt-rules.md for why
 * storing the basis is what stops a "reduce to 40%" dial from trimming another
 * 40% off itself on the next save.
 *
 * Both are released by AccountLinkReleaser when Accounts is switched off: this
 * is a live-derived value, so it owes a freeze path the way the category link
 * does not.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('debt_accounts', function (Blueprint $table) {
            $table->decimal('monthly_charge', 10, 2)->nullable()->after('minimum_payment');
            $table->json('charge_derivation')->nullable()->after('monthly_charge');
        });
    }

    public function down(): void
    {
        Schema::table('debt_accounts', function (Blueprint $table) {
            $table->dropColumn(['monthly_charge', 'charge_derivation']);
        });
    }
};
