<?php

namespace App\Guidance\Rules;

use App\Enums\GoalTargetSource;
use App\Guidance\Arrival;
use App\Guidance\Cadence;
use App\Guidance\Channel;
use App\Guidance\GuidanceRule;
use App\Guidance\Nudge;
use App\Guidance\Severity;
use App\Models\DebtAccount;
use App\Models\SavingsGoal;
use App\Models\User;
use App\Support\UserClock;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Number;

/**
 * A goal saving to clear a debt, as that debt's promotional rate nears its end.
 *
 * The reader configured this pairing themselves (`GoalTargetSource::DebtBalances`,
 * which SavingsVersusDebt only calls favorable while a promotion runs), so the
 * promotion's end date is the date the whole goal exists to beat. Nothing else
 * says so: deferred-interest-deadline reads payments rather than savings, and
 * goal-reached waits for the goal to fill whatever the calendar says.
 *
 * Two shapes. **Covered**: the goal holds enough, and the CTA opens its Finish
 * modal, the close-out that pays the debt and records it in one act. **Short**:
 * it does not, and the nudge says by how much and that paying what it holds
 * still shrinks the balance the higher rate lands on.
 *
 * **Re-arms as the date closes in.** A dismissal 60 days out comes back at 30,
 * 14 and 7 days, and when a short goal becomes covered. That is the re-arm rule
 * (GuidanceRule::rearms()) doing what a monthly cadence cannot: a deadline is
 * an event, not a period.
 */
class DebtGoalDeadlineRule extends GuidanceRule
{
    /** How far ahead it starts watching. */
    private const DAYS_AHEAD = 60;

    /** Thresholds a dismissal does not survive, nearest last. */
    private const WINDOWS = [60, 30, 14, 7];

    public function key(): string
    {
        return 'debt-goal-deadline';
    }

    public function label(): string
    {
        return 'A goal saving to clear a debt, near its deadline';
    }

    public function description(): string
    {
        return 'Savings goals set up to clear a debt, as that debt\'s promotional rate nears its end.';
    }

    public function helpKey(): ?string
    {
        return 'debt-promotional-rates';
    }

    /** Beside deferred-interest-deadline: a hard date with a cost behind it. */
    public function priority(): int
    {
        return 8;
    }

    /** In the digest too: a reader who has stopped signing in still has the date. */
    public function channels(): array
    {
        return [Channel::InApp, Channel::Email];
    }

    public function cadence(): Cadence
    {
        return Cadence::Monthly;
    }

    public function dormantReason(User $user): ?string
    {
        return SavingsGoal::forUser()->open()
            ->where('target_source', GoalTargetSource::DebtBalances->value)
            ->doesntExist()
            ? 'once a savings goal is saving to clear a debt'
            : null;
    }

    public function evaluate(User $user): ?Nudge
    {
        $today = UserClock::today();
        $debts = DebtAccount::forUser()->open()->get();

        $race = SavingsGoal::forUser()->open()->with('accounts')
            ->where('target_source', GoalTargetSource::DebtBalances->value)
            ->get()
            ->map(fn (SavingsGoal $goal) => $this->raceFor($goal, $debts, $today))
            ->filter()
            ->sortBy('deadline')
            ->first();

        if ($race === null) {
            return null;
        }

        /** @var SavingsGoal $goal */
        $goal = $race['goal'];
        /** @var Collection<int, DebtAccount> $racing */
        $racing = $race['debts'];
        /** @var Carbon $deadline */
        $deadline = $race['deadline'];

        $owed = round($racing->sum(fn (DebtAccount $d) => (float) $d->balance), 2);
        $saved = $goal->currentAmount();
        $covered = (int) round($saved * 100) >= (int) round($owed * 100);
        $deferred = $racing->contains(fn (DebtAccount $d) => $d->defersInterest($today));
        $names = $racing->pluck('name')->join(', ', ' and ');
        $date = $deadline->format('M j, Y');
        $days = (int) $today->diffInDays($deadline);
        $after = $deferred
            ? 'avoids the deferred interest, which is charged all at once on any balance left after that date'
            : 'stops '.($racing->count() > 1 ? 'them' : 'it').' going to the regular rate';

        $context = [
            'goal_id' => $goal->id,
            'debt_ids' => $racing->pluck('id')->all(),
            'deadline' => $deadline->toDateString(),
            'window' => $this->window($days),
            'covered' => $covered,
        ];

        if ($covered) {
            return new Nudge(
                key: $this->key(),
                title: "{$goal->name} can clear {$names} before {$date}",
                body: "You set up {$goal->name} to pay off {$names} before the promotional rate ends on {$date}, "
                    ."{$days} days from now. It holds ".Number::currency($saved).' against '.Number::currency($owed)
                    ." owed. Paying it off before then {$after}. Finishing the goal records the payment and "
                    .'closes the debt in one step.',
                ctaLabel: 'Finish the goal',
                ctaUrl: Arrival::url(route('savings-goals.index'), $this->key(), $goal->id, 'finish'),
                severity: $deferred ? Severity::Warning : Severity::Info,
                context: $context,
            );
        }

        return new Nudge(
            key: $this->key(),
            title: "{$goal->name} is ".Number::currency($owed - $saved)." short of clearing {$names} by {$date}",
            body: "You set up {$goal->name} to pay off {$names} before the promotional rate ends on {$date}, "
                ."{$days} days from now. It holds ".Number::currency($saved).' of the '.Number::currency($owed)
                .' owed. Paying in what it holds before then still shrinks the balance '
                .($deferred ? 'the deferred interest is charged on' : 'the regular rate lands on').'.',
            ctaLabel: 'Go to savings goals',
            ctaUrl: route('savings-goals.index'),
            severity: $deferred ? Severity::Warning : Severity::Info,
            context: $context,
        );
    }

    /** What the Got it row says brings a dismissal back early; see rearms(). */
    public function rearmsWhen(): ?string
    {
        $windows = array_slice(self::WINDOWS, 1);

        return 'It comes back sooner as the promotion ends ('.implode(', ', array_slice($windows, 0, -1)).' and '.end($windows)
            .' days out), when the goal comes to cover the debt, or if the goal or the date changes.';
    }

    /**
     * The debts this goal is racing, and the date: those of its debts whose
     * promotion is still running and ends within the window. A goal naming no
     * debts means every debt, as GoalTargetSource::params() says.
     *
     * @param  Collection<int, DebtAccount>  $debts
     * @return array{goal: SavingsGoal, debts: Collection<int, DebtAccount>, deadline: Carbon}|null
     */
    private function raceFor(SavingsGoal $goal, Collection $debts, Carbon $today): ?array
    {
        $ids = $goal->targetDerivation()->params['debt_ids'] ?? [];
        $mine = $ids === [] ? $debts : $debts->whereIn('id', $ids);

        $racing = $mine->filter(fn (DebtAccount $d) => (float) $d->balance > 0
            && $d->hasPromo()
            && ! $d->promoExpired($today)
            && $d->promo_ends_on->lte($today->copy()->addDays(self::DAYS_AHEAD)));

        if ($racing->isEmpty()) {
            return null;
        }

        $deadline = $racing->min(fn (DebtAccount $d) => $d->promo_ends_on);

        // Only the debts ending on that first date: a second promotion months
        // later is its own race and should not swell this one's figure.
        $first = $racing->filter(fn (DebtAccount $d) => $d->promo_ends_on->isSameDay($deadline))->values();

        return ['goal' => $goal, 'debts' => $first, 'deadline' => Carbon::parse($deadline)->startOfDay()];
    }

    /** The nearest threshold at or above this many days out. */
    private function window(int $days): int
    {
        $window = self::WINDOWS[0];

        foreach (self::WINDOWS as $threshold) {
            if ($days <= $threshold) {
                $window = $threshold;
            }
        }

        return $window;
    }

    /**
     * Back for a different goal or date, a nearer threshold than the one
     * dismissed, or a short goal that has become covered (the moment Finish
     * starts to work).
     */
    public function rearms(Nudge $nudge, array $answered): bool
    {
        if (! isset($answered['window'])) {
            return false;
        }

        return ($answered['goal_id'] ?? null) !== $nudge->context['goal_id']
            || ($answered['deadline'] ?? null) !== $nudge->context['deadline']
            || (int) $answered['window'] > $nudge->context['window']
            || (($answered['covered'] ?? false) === false && $nudge->context['covered'] === true);
    }
}
