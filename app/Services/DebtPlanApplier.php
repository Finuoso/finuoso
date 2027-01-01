<?php

namespace App\Services;

use App\DebtPlanning\TransferPayments;
use App\Enactment\DebtPlanEnactment;
use App\Enums\BalanceReadingKind;
use App\Enums\RolloverScope;
use App\Models\DebtAccount;
use App\Models\DebtBalanceReading;
use App\Models\DebtPlan;
use App\Models\DebtPlanSetting;
use App\Models\EnactmentItem;
use App\Support\UserClock;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Number;

/**
 * Turn a plan into the user's actual position: the transfer made, the lump sum
 * paid, the refinance taken, and the plan's own payment settings adopted as
 * the current course.
 *
 * This is what replaced "Make active". That button wrote one column
 * (`debt_plan_settings.active_plan_id`), changed no figure, and highlighted a
 * row whose numbers were already in the comparison table beside it — a verb
 * with no object. What a reader wants after choosing a plan is for the plan to
 * have happened.
 *
 * Three things hold it together.
 *
 * It reads the projector's **own** action walk (`derivedDebts(..., dropPaidOff:
 * false)`) rather than re-running the actions here, so what is written is
 * exactly what the page projected. The unfiltered flag matters: applyActions()
 * normally drops a debt an action cleared, and those are precisely the rows
 * this has to write a zero onto.
 *
 * A cleared debt is **frozen at its endpoint, never deleted** — the clamp the
 * Account::deleting hook and AccountLinkReleaser both use. Whether a paid-off
 * card should be removed is the user's call, and a plan is not the place to
 * make it for them.
 *
 * And it is **one-way**. There is no undo and no snapshot: the confirm modal
 * renders preview() line by line before anything is written, which is where
 * the safety lives.
 */
class DebtPlanApplier
{
    public function __construct(
        private DebtPlanProjector $projector,
        private DebtPlanEnactment $enactment,
        private EnactmentRecorder $recorder,
        private DebtPayoffCalculator $calculator,
    ) {}

    /**
     * Every change applying this plan would make, in the order a reader wants
     * to check them: what happens to each debt they already have, then what is
     * created, then what the current course becomes.
     *
     * Pure — it writes nothing, and is safe to call on every plan card.
     *
     * @param  Collection<int, DebtAccount>  $debts
     * @return array{
     *     debts: list<array{name: string, kind: string, from: float, to: float, detail: string|null}>,
     *     created: list<array{name: string, balance: float, detail: string}>,
     *     settings: list<array{label: string, from: string, to: string}>,
     *     payments: TransferPayments|null,
     *     empty: bool
     * }
     */
    public function preview(DebtPlan $plan, Collection $debts, DebtPlanSetting $settings, ?Carbon $today = null): array
    {
        $today ??= UserClock::today();
        $derived = $this->projector->derivedDebts($plan, $debts, $today, dropPaidOff: false);

        $changes = [];
        $created = [];

        foreach ($derived as $after) {
            // Derived rows carry negative ids so they can never collide with a
            // stored one — that is how a brand-new card is told apart here.
            if ((int) $after->id <= 0) {
                $created[] = [
                    'name' => (string) $after->name,
                    'balance' => (float) $after->balance,
                    'detail' => $this->terms($after),
                ];

                continue;
            }

            $before = $debts->firstWhere('id', $after->id);

            if ($before === null) {
                continue;
            }

            $changes = [...$changes, ...$this->diff($before, $after, $today)];
        }

        $settingChanges = $this->settingsDiff($plan, $settings);

        return [
            'debts' => $changes,
            'created' => $created,
            'settings' => $settingChanges,
            'payments' => $this->payments($plan, $debts, $derived, $today),
            'empty' => $changes === [] && $created === [] && $settingChanges === [],
        ];
    }

    /**
     * Commit it. One transaction: a half-applied plan would leave the user
     * with a transferred balance and no card to hold it.
     *
     * @param  Collection<int, DebtAccount>  $debts
     */
    public function apply(DebtPlan $plan, Collection $debts, DebtPlanSetting $settings, ?Carbon $today = null): void
    {
        // An instant, so it is taken before the reader's calendar day is: a day
        // that can differ from the app's, joined to the app's time, is a moment
        // that never happened.
        $applied = $today === null ? Carbon::now() : $today->copy()->setTimeFrom(Carbon::now());
        $today ??= UserClock::today();
        $derived = $this->projector->derivedDebts($plan, $debts, $today, dropPaidOff: false);

        // Translated *before* anything is written, and it has to be: write()
        // mutates the stored debts in place and the settings fill below
        // replaces the very monthly amount the payment follow-up compares
        // against. Asked afterwards, every "it is still $X until…" sentence
        // would compare the new state with itself and read as no change at all.
        $follow = $this->enactment->for($plan, $debts, $settings, $today);

        DB::transaction(function () use ($applied, $plan, $debts, $derived, $settings, $follow) {
            foreach ($derived as $after) {
                if ((int) $after->id <= 0) {
                    $this->create($after, $plan);

                    continue;
                }

                $before = $debts->firstWhere('id', $after->id);

                if ($before !== null) {
                    $this->write($before, $after);
                }
            }

            $settings->fill([
                'strategy' => $plan->strategy,
                // The *effective* pool, never the raw column: a plan that named
                // no amount is running at the course's own, so transplanting
                // its null would null the very figure it was following and drop
                // the reader to bare minimums — an apply that lowers a payment
                // nobody asked to lower.
                'monthly_pool' => $plan->effectivePool($settings),
                'extra_payment' => $plan->extra_payment,
                'rollover' => $plan->rollover,
                'min_cascade_apr' => $plan->min_cascade_apr,
                // A plan saved with its own limit brings it as the reader's
                // rate, so the course never holds a limit its rate field denies.
                'high_interest_apr' => $plan->scope() === RolloverScope::HighInterest
                    ? $plan->min_cascade_apr
                    : $settings->high_interest_apr,
            ])->save();

            // A label, not a state: the plan stays live, editable and in the
            // comparison table. What it buys is the caution the card can now
            // print — its moves are in the debts, so its row projects them a
            // second time until its actions are removed.
            $plan->forceFill(['applied_at' => $applied])->save();

            // Inside the transaction on purpose: the writes above have just
            // made the app's records a claim about the world, and this list is
            // the record that nobody has made that claim true yet. One without
            // the other is the gap the feature exists to close.
            $this->recorder->record(
                EnactmentItem::SOURCE_DEBT_PLAN,
                $plan->id,
                (string) $plan->name,
                $follow,
                $applied,
            );
        });
    }

    /**
     * What the cards a partial transfer touches are paid, together, once the
     * whole plan has run: read off the rows about to be written rather than off
     * the action, so a later move on the same card cannot leave this step
     * quoting a payment Apply does not write. Null when no balance is split.
     *
     * @param  Collection<int, DebtAccount>  $debts
     * @param  Collection<int, DebtAccount>  $derived
     */
    private function payments(DebtPlan $plan, Collection $debts, Collection $derived, Carbon $today): ?TransferPayments
    {
        $split = collect($this->projector->narrate($plan, $debts, $today))->pluck('payments')->filter();
        $paid = fn (int $id) => ($after = $derived->firstWhere('id', $id)) === null
            ? 0.0
            : $this->calculator->committedPayment($after, $today);

        // A card one transfer opened and the next moved off is a new card here.
        $sources = $split->flatMap(fn (TransferPayments $p) => $p->sources)->unique('id')
            ->filter(fn (array $source) => $source['id'] > 0)
            ->map(fn (array $source) => [
                'from' => $this->calculator->committedPayment($debts->firstWhere('id', $source['id']), $today),
                'to' => $paid($source['id']),
            ] + $source);
        $cards = $split->flatMap(fn (TransferPayments $p) => $p->cards)
            ->map(fn (array $card) => ['payment' => $paid($card['id'])] + $card)
            ->filter(fn (array $card) => $card['payment'] > 0);

        return $sources->isEmpty() || $cards->isEmpty()
            ? null
            : new TransferPayments($sources->values()->all(), $cards->values()->all());
    }

    /**
     * One stored debt, before and after.
     *
     * @return list<array{name: string, kind: string, from: float, to: float, detail: string|null}>
     */
    private function diff(DebtAccount $before, DebtAccount $after, Carbon $today): array
    {
        $changes = [];
        $floor = (float) ($after->balance_target ?? 0);

        if ($this->moved((float) $before->balance, (float) $after->balance)) {
            $changes[] = [
                'name' => (string) $before->name,
                'kind' => (float) $after->balance <= $floor ? 'cleared' : 'balance',
                'from' => (float) $before->balance,
                'to' => (float) $after->balance,
                'detail' => null,
            ];
        }

        if ($this->moved((float) $before->apr_pct, (float) $after->apr_pct)) {
            $changes[] = [
                'name' => (string) $before->name,
                'kind' => 'apr',
                'from' => (float) $before->apr_pct,
                'to' => (float) $after->apr_pct,
                'detail' => $before->hasPromo() && ! $after->hasPromo()
                    ? 'the existing promotional rate ends with it'
                    : null,
            ];
        }

        if ($this->moved((float) $before->minimum_payment, (float) $after->minimum_payment)) {
            $changes[] = [
                'name' => (string) $before->name,
                'kind' => 'minimum_payment',
                'from' => (float) $before->minimum_payment,
                'to' => (float) $after->minimum_payment,
                'detail' => $this->minimumDetail($after, $today),
            ];
        }

        return $changes;
    }

    /**
     * The issuer sets a minimum and Finuoso does not, so the figure about to
     * replace the one off the reader's statement says where the real one is.
     */
    private function minimumDetail(DebtAccount $after, Carbon $today): string
    {
        $committed = $this->calculator->committedPayment($after, $today);

        return ($committed > (float) $after->minimum_payment
            ? sprintf('Its pay by date needs %s a month, so that is what the plan pays. ', Number::currency($committed))
            : '').'Its next statement sets the real one.';
    }

    /** @return list<array{label: string, from: string, to: string}> */
    private function settingsDiff(DebtPlan $plan, DebtPlanSetting $settings): array
    {
        $money = fn (mixed $v) => $v === null ? 'not set' : '$'.number_format((float) $v, 2);

        $rows = [
            ['Strategy', $settings->strategy->label(), $plan->strategy->label()],
            // Effective on both sides, matching the transplant above — an
            // inheriting plan changes nothing here, so array_filter drops the
            // row rather than announcing a move to "not set".
            ['Monthly amount for debt', $money($settings->monthly_pool), $money($plan->effectivePool($settings))],
            ['Extra monthly payment', $money($settings->extra_payment), $money($plan->extra_payment)],
            [
                'Roll finished payments into',
                $settings->scope()->labelAt((float) $settings->min_cascade_apr),
                $plan->scope()->labelAt((float) $plan->min_cascade_apr),
            ],
        ];

        return array_values(array_map(
            fn (array $r) => ['label' => $r[0], 'from' => $r[1], 'to' => $r[2]],
            array_filter($rows, fn (array $r) => $r[1] !== $r[2]),
        ));
    }

    /** Copy the reshaped terms onto the stored row. */
    private function write(DebtAccount $before, DebtAccount $after): void
    {
        $before->forceFill([
            'balance' => round((float) $after->balance, 2),
            'apr_pct' => $after->apr_pct,
            'promo_apr_pct' => $after->promo_apr_pct,
            'promo_ends_on' => $after->promo_ends_on,
            'deferred_interest' => (bool) $after->deferred_interest,
            'minimum_payment' => $after->minimum_payment,
        ])->save();

        // A baseline, not a report: the plan moved this balance, the reader
        // did not pay it down. Progress is measured from here, never across it.
        DebtBalanceReading::record($before, BalanceReadingKind::Baseline);
    }

    /** A derived card becomes a real one, owned and (unlinked) uncategorized. */
    private function create(DebtAccount $derived, DebtPlan $plan): void
    {
        // forceFill for the owner: `user_id` is out of $fillable (see
        // BelongsToUser) and the new card belongs to the plan's owner.
        $card = new DebtAccount([
            'name' => $derived->name,
            'balance' => round((float) $derived->balance, 2),
            'apr_pct' => $derived->apr_pct,
            'promo_apr_pct' => $derived->promo_apr_pct,
            'promo_ends_on' => $derived->promo_ends_on,
            'deferred_interest' => (bool) $derived->deferred_interest,
            'minimum_payment' => $derived->minimum_payment,
            'balance_target' => $derived->balance_target,
            'pay_by_date' => $derived->pay_by_date,
        ]);

        $card->forceFill(['user_id' => $plan->user_id])->save();
        DebtBalanceReading::record($card, BalanceReadingKind::Baseline);
    }

    private function terms(DebtAccount $debt): string
    {
        $pct = fn (mixed $v) => rtrim(rtrim(number_format((float) $v, 2), '0'), '.').'%';

        if (! $debt->hasPromo()) {
            return sprintf('%s, paying $%s a month', $pct($debt->apr_pct), number_format((float) $debt->minimum_payment, 2));
        }

        return sprintf(
            '%s until %s, then %s, paying $%s a month',
            $pct($debt->promo_apr_pct),
            $debt->promo_ends_on->format('M Y'),
            $pct($debt->apr_pct),
            number_format((float) $debt->minimum_payment, 2),
        );
    }

    /** Cents, not floats: a rounding tail is not a change worth printing. */
    private function moved(float $before, float $after): bool
    {
        return round($before - $after, 4) !== 0.0;
    }
}
