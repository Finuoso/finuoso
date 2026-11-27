<?php

namespace App\DebtPlanning;

use App\Enums\PayoffStrategy;
use App\Models\DebtAccount;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * What an action needs to know beyond its own params.
 *
 * It replaced a bare Carbon argument when lump sums learned to spill their
 * excess: money that outruns its named targets has to go somewhere, and
 * "somewhere" is whichever debt the *plan's* strategy would have paid next —
 * which an action had no way to ask. A context object rather than a fourth
 * positional argument because the timed-events work on ROADMAP wants
 * `start_month` in the same slot, and threading that as a fifth would be the
 * point at which every signature stops being readable.
 *
 * It carries no debts: the collection is already apply()'s first argument and
 * is mutated as the plan runs, so a copy held here would go stale immediately.
 */
class PlanContext
{
    public function __construct(
        public readonly Carbon $today,
        public readonly PayoffStrategy $strategy = PayoffStrategy::Avalanche,
    ) {}

    /**
     * The debts in the order this plan's strategy would pay them, at month 0.
     *
     * A deliberate re-statement of DebtPayoffCalculator's own ordering rather
     * than a call into it: the calculator sorts its internal per-month state,
     * which does not exist yet when actions run. The tie-breaks match it
     * (avalanche breaks ties on the smaller balance, snowball on the higher
     * rate) so a spill never lands somewhere the simulation would not have.
     *
     * @param  Collection<int, DebtAccount>  $debts
     * @return Collection<int, DebtAccount>
     */
    public function order(Collection $debts): Collection
    {
        // A closure returning a *list* rather than sortBy()'s array form: the
        // array form treats a callable as a two-argument comparator, not as a
        // key extractor, so the obvious spelling silently sorts by nothing.
        return $this->strategy === PayoffStrategy::Snowball
            ? $debts->sortBy(fn (DebtAccount $d) => [
                (float) $d->balance,
                -$this->currentApr($d),
            ])->values()
            : $debts->sortBy(fn (DebtAccount $d) => [
                -$this->currentApr($d),
                (float) $d->balance,
            ])->values();
    }

    /**
     * The rate a debt is charging today — the promotional one while it runs.
     *
     * The rule itself moved to DebtAccount::currentApr() when the savings page's
     * debt source needed it and had no business building a PlanContext to ask.
     * This stays as the spelling every ordering call site already uses, and as
     * the one place this context's own `today` is bound to it.
     */
    public function currentApr(DebtAccount $debt): float
    {
        return $debt->currentApr($this->today);
    }
}
