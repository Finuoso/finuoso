<?php

namespace App\Guidance\Rules;

use App\Guidance\Cadence;
use App\Guidance\GuidanceRule;
use App\Guidance\Nudge;
use App\Guidance\Severity;
use App\Models\RetirementAccount;
use App\Models\User;
use Illuminate\Support\Number;

/**
 * An account with money in it and no expected return.
 *
 * A zero rate makes future value collapse to simple addition, so the projection
 * silently understates — the balance grows by exactly what is paid in and not a
 * cent more. From the user's side that is indistinguishable from a correctness
 * bug, which is why this is a Warning rather than a prompt: nothing on the page
 * looks wrong, the numbers are just quietly too small.
 *
 * The test is a balance *or* a contribution, not a balance alone. An empty
 * account being paid into every month compounds just as wrongly.
 */
class RetirementReturnUnsetRule extends GuidanceRule
{
    public function key(): string
    {
        return 'retirement-return-unset';
    }

    public function label(): string
    {
        return 'Retirement account with no growth rate';
    }

    public function description(): string
    {
        return 'An account holding or receiving money with its expected return left at zero.';
    }

    public function priority(): int
    {
        return 50;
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

    public function helpKey(): ?string
    {
        return 'retirement-expected-return';
    }

    public function evaluate(User $user): ?Nudge
    {
        // A null rate is not a zero one: it means the account states a mix and
        // asks for the rate to be derived, which SQL already excludes from the
        // `<= 0` test since NULL never satisfies a comparison. The second
        // branch is the account that states *neither*, which validation refuses
        // to create but a factory or an older row can still hold — same silent
        // understatement, same warning.
        $accounts = RetirementAccount::forUser()
            ->where(fn ($q) => $q->where('balance', '>', 0)->orWhere('monthly_contribution', '>', 0))
            ->where(fn ($q) => $q
                ->where('expected_return_pct', '<=', 0)
                ->orWhere(fn ($n) => $n->whereNull('expected_return_pct')->whereNull('allocation')))
            ->get();

        if ($accounts->isEmpty()) {
            return null;
        }

        $names = $accounts->pluck('name')->all();
        $held = round((float) $accounts->sum('balance'), 2);

        return new Nudge(
            key: $this->key(),
            title: count($names) === 1
                ? $names[0].' is projected with no growth at all'
                : count($names).' retirement accounts are projected with no growth at all',
            body: 'An expected return of zero makes the projection add up your contributions and '
                .'stop there, so '.Number::currency($held).' is shown growing by nothing over '
                .'decades. Even a conservative rate changes the answer enormously — this is the '
                .'one blank on the page that makes every other figure too low.',
            ctaLabel: 'Set a growth rate',
            ctaUrl: route('retirement.accounts'),
            severity: Severity::Warning,
            context: ['accounts' => $names, 'balance' => $held],
        );
    }
}
