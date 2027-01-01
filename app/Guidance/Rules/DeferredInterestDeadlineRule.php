<?php

namespace App\Guidance\Rules;

use App\Guidance\Cadence;
use App\Guidance\Channel;
use App\Guidance\GuidanceRule;
use App\Guidance\Nudge;
use App\Guidance\Severity;
use App\Models\DebtAccount;
use App\Models\DebtPlanSetting;
use App\Models\User;
use App\Services\DebtPlanProjector;
use App\Support\CurrentUser;
use App\Support\PromoGoals;
use App\Support\UserClock;
use Illuminate\Support\Number;

/**
 * The most expensive thing this app can warn about.
 *
 * A deferred-interest promotion waives nothing. Every month of interest accrues
 * quietly at the regular rate and is charged in full the moment the deadline
 * passes with a balance still outstanding — so the difference between clearing
 * it a month early and a month late is not a month of interest, it is all of
 * them. That cliff is invisible on a statement until it has already happened,
 * which is exactly the shape of thing guidance exists for.
 *
 * It fires only when the current payment will *not* clear the balance in time,
 * so a user on course to make it is never nagged, and it names the payment that
 * would.
 */
class DeferredInterestDeadlineRule extends GuidanceRule
{
    /** Far enough out to still be fixable by changing the monthly payment. */
    private const MONTHS_AHEAD = 6;

    public function __construct(private DebtPlanProjector $projector) {}

    public function key(): string
    {
        return 'deferred-interest-deadline';
    }

    public function label(): string
    {
        return 'Deferred interest about to be charged';
    }

    public function description(): string
    {
        return 'Promotional balances whose interest is only postponed, and will not be cleared in time.';
    }

    public function helpKey(): ?string
    {
        return 'debt-promotional-rates';
    }

    /** Ahead of everything else: it is the only one with a hard deadline and a cliff behind it. */
    public function priority(): int
    {
        return 5;
    }

    /** Also in the email digest, for a reader who has stopped signing in (docs/prompt-rules.md). */
    public function channels(): array
    {
        return [Channel::InApp, Channel::Email];
    }

    public function cadence(): Cadence
    {
        return Cadence::Monthly;
    }

    /** Snoozing past the deadline would defeat the purpose. */
    public function snoozeDays(): int
    {
        return 14;
    }

    public function dormantReason(User $user): ?string
    {
        return DebtAccount::forUser()->open()->where('deferred_interest', true)->doesntExist()
            ? 'once you have a debt whose interest is deferred rather than waived'
            : null;
    }

    public function evaluate(User $user): ?Nudge
    {
        $today = UserClock::today();
        $debts = DebtAccount::forUser()->open()->get();
        $ending = $debts->filter(fn (DebtAccount $debt) => $debt->deferred_interest
            && $debt->promo_ends_on?->betweenIncluded($today, $today->copy()->addMonths(self::MONTHS_AHEAD)));

        if ($ending->isEmpty()) {
            return null;
        }

        // The course itself, as the Overview projects it: a card the monthly
        // amount or a savings goal clears in time is nothing to warn about.
        $risks = $this->projector->project(
            null,
            PromoGoals::onto($debts),
            DebtPlanSetting::forUser()->first() ?? new DebtPlanSetting(['user_id' => CurrentUser::id()]),
        )['deferred_risks'];

        $exposed = $ending
            ->map(fn (DebtAccount $debt) => ['debt' => $debt, 'at_risk' => $risks[$debt->id] ?? 0.0])
            ->filter(fn (array $row) => $row['at_risk'] > 0)
            ->sortByDesc('at_risk')
            ->values();

        if ($exposed->isEmpty()) {
            return null;
        }

        $worst = $exposed->first();
        $debt = $worst['debt'];
        $total = round($exposed->sum('at_risk'), 2);
        $count = $exposed->count();

        return new Nudge(
            key: $this->key(),
            title: $count > 1
                ? "{$count} deferred-interest balances won't be cleared in time"
                : "{$debt->name} won't be cleared before its interest is charged",
            body: $count > 1
                ? Number::currency($total).' of interest has been building on these balances and will be '
                    .'charged in full when their promotional periods end. Clearing each balance before its '
                    .'deadline is the only thing that avoids it.'
                : "At your current payment, {$debt->name} still has a balance when its promotion ends on "
                    .$debt->promo_ends_on->format('M j, Y').'. '.Number::currency($worst['at_risk'])
                    .' of interest has been accruing all along and would be charged at once. Paying it off '
                    .'before that date avoids the whole amount.',
            ctaLabel: 'Look at your debts',
            ctaUrl: route('debt-advisor.debts'),
            severity: Severity::Warning,
            context: ['debt_ids' => $exposed->pluck('debt.id')->all(), 'at_risk' => $total],
        );
    }
}
