<?php

namespace App\Guidance\Rules;

use App\Guidance\Cadence;
use App\Guidance\GuidanceRule;
use App\Guidance\Nudge;
use App\Models\RetirementAccount;
use App\Models\User;
use Illuminate\Support\Carbon;

/**
 * Balances nobody has confirmed in over a year.
 *
 * Everything the planner says compounds from these figures, so a balance a year
 * out of date is not a small error — it is the base of an exponent. This asks
 * rather than corrects, because the app has no way to know a real balance.
 *
 * **A linked account is asked about only when its ledger has moved on.** Its
 * balance is read from the ledger on save, so one that still matches is right
 * however old it is, and one that does not needs a save rather than a statement
 * (the ledger link rule in docs/retirement-rules.md).
 *
 * Annually, and not more often: the honest cadence for a figure most people
 * update when their statement arrives.
 */
class RetirementBalancesStaleRule extends GuidanceRule
{
    private const STALE_MONTHS = 12;

    public function key(): string
    {
        return 'retirement-balances-stale';
    }

    public function label(): string
    {
        return 'Retirement balances not checked lately';
    }

    public function description(): string
    {
        return 'Retirement account balances untouched for a year or more, with every projection compounding from them.';
    }

    public function priority(): int
    {
        return 70;
    }

    public function cadence(): Cadence
    {
        return Cadence::Annually;
    }

    public function dormantReason(User $user): ?string
    {
        return RetirementAccount::forUser()->doesntExist()
            ? 'once you add a retirement account'
            : null;
    }

    public function evaluate(User $user): ?Nudge
    {
        $accounts = RetirementAccount::forUser()->with('account')->get();

        if ($accounts->isEmpty()) {
            return null;
        }

        $touched = Carbon::parse($accounts->max('updated_at'));

        if ($touched->greaterThan(Carbon::now()->subMonths(self::STALE_MONTHS))) {
            return null;
        }

        $doubtful = $accounts->reject(fn (RetirementAccount $account) => $account->account !== null
            && abs($account->account->heldBalance() - (float) $account->balance) < 0.005);

        if ($doubtful->isEmpty()) {
            return null;
        }

        $linked = $doubtful->whereNotNull('account_id');

        return new Nudge(
            key: $this->key(),
            title: 'Your retirement balances are over a year old',
            body: 'Nothing in your retirement accounts has been updated since '
                .$touched->format('F Y').'. Every figure on the planner compounds from those '
                .'balances, so a year of drift at the start becomes a much larger one by the time '
                .'you retire. '
                .($linked->count() === $doubtful->count()
                    ? 'The ledger behind '.$linked->pluck('name')->join(', ', ' and ').' has moved since. '
                        .'Open the account here and save it to bring in what the ledger reads now.'
                    : 'Worth a few minutes with your latest statements.'
                        .($linked->isEmpty() ? '' : ' An account linked to a ledger only needs saving, which brings in what the ledger reads now.')),
            ctaLabel: 'Update your balances',
            ctaUrl: route('retirement.accounts'),
            context: ['last_updated' => $touched->toDateString()],
        );
    }
}
