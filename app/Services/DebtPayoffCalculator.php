<?php

namespace App\Services;

use App\Models\DebtAccount;
use App\Support\UserClock;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

class DebtPayoffCalculator
{
    public const MAX_MONTHS = 600;

    /**
     * Run the month-by-month payoff simulation for both strategies.
     *
     * The monthly pool is every account's committed payment plus $extra, where
     * a committed payment is the minimum — or, when a pay-by date is set, the
     * amount required to reach the balance target by that date if larger.
     * Payments freed by fully paid-off debts stay in the pool and cascade in
     * strategy order (unless $rollover is off, in which case they leave the
     * plan, starting with whatever the payoff month itself left unused); a
     * debt paid down to a balance target above zero keeps its payment reserved
     * (the remaining balance still needs servicing). Discretionary money
     * (extra + freed payments) only goes to debts whose current effective rate
     * is at least $minCascadeApr.
     *
     * $pool is the alternative to $extra and overrides it: an *absolute*
     * monthly figure ("I have $1,400 a month for debt") floored at the sum of
     * the committed payments, rather than a top-up computed from them. See
     * simulate() for why the difference is not cosmetic.
     *
     * @param  Collection<int, DebtAccount>  $debts
     */
    public function compare(Collection $debts, float $extra = 0, ?Carbon $today = null, bool $rollover = true, float $minCascadeApr = 0, ?float $pool = null): array
    {
        $today ??= UserClock::today();

        $avalanche = $this->simulate($debts, 'avalanche', $extra, $today, $rollover, $minCascadeApr, $pool);
        $snowball = $this->simulate($debts, 'snowball', $extra, $today, $rollover, $minCascadeApr, $pool);

        return [
            'avalanche' => $avalanche,
            'snowball' => $snowball,
            'monthly_total' => $avalanche['monthly_total'],
            'interest_saved_by_avalanche' => $avalanche['never_pays_off'] || $snowball['never_pays_off']
                ? null
                : round($snowball['total_interest'] - $avalanche['total_interest'], 2),
            'months_saved_by_avalanche' => $avalanche['never_pays_off'] || $snowball['never_pays_off']
                ? null
                : $snowball['months'] - $avalanche['months'],
        ];
    }

    /**
     * One strategy, month by month.
     *
     * $pool overrides $extra when given. The distinction matters because the
     * default pool is *derived* from the committed payments, so anything that
     * lowers one — a promotional rate cutting a pay-by requirement — shrinks
     * the whole plan and hands the saving back rather than redirecting it.
     * That is the defect promoPayByRelief() exists to report. An absolute pool
     * is the user's own budget figure and does not move when a rate does; it is
     * floored at the committed total, since minimums are not optional.
     *
     * A debt carrying a monthly_charge takes that much new spending on every
     * month it is still open — a card being paid down that is also still being
     * used. It posts after interest and before the payment, so net progress is
     * payment − interest − charge, and a plan whose payments do not clear all
     * three never converges. The figure is a stored column, never a ledger
     * read: this class stays query-free, and App\Services\CardChargeObserver is
     * the only thing that looks at transactions. See the charge forecast rule
     * in docs/debt-rules.md.
     */
    public function simulate(Collection $debts, string $strategy, float $extra = 0, ?Carbon $today = null, bool $rollover = true, float $minCascadeApr = 0, ?float $pool = null): array
    {
        $today ??= UserClock::today();

        $open = $debts
            ->map(function (DebtAccount $d) use ($today) {
                $target = (float) ($d->balance_target ?? 0);
                $promoMonths = $this->promoMonths($d, $today);
                $required = $this->requiredPayment($d, $target, $promoMonths, $today);

                return (object) [
                    'id' => $d->id,
                    'name' => $d->name,
                    'balance' => (float) $d->balance,
                    'apr' => (float) $d->apr_pct,
                    'promo_apr' => (float) ($d->promo_apr_pct ?? 0),
                    'promo_months' => $promoMonths,
                    'minimum' => (float) $d->minimum_payment,
                    'required' => $required,
                    'committed' => max((float) $d->minimum_payment, $required ?? 0),
                    'target' => $target,
                    // New spending this card keeps taking on. Zero for every
                    // debt that models none, which is the default and is what
                    // every projection read before the column existed.
                    'charge' => $d->monthlyCharge(),
                    // Interest deferred rather than waived, shadow-accrued at
                    // the regular rate and charged in full the month after the
                    // promo unless the balance was cleared in time.
                    'defers' => (bool) $d->deferred_interest && $promoMonths > 0,
                    'deferred' => 0.0,
                    'done' => false,
                ];
            })
            ->filter(fn ($d) => $d->balance > $d->target)
            ->values();

        // Snowball order is fixed by starting balance; avalanche re-ranks each
        // month because promotional rates change which debt is most expensive.
        $snowballOrder = $open->sortBy([['balance', 'asc'], ['apr', 'desc']])->values();

        $committedTotal = (float) $open->sum('committed');
        $pool = $pool !== null ? max($pool, $committedTotal) : $committedTotal + $extra;
        $reserved = 0.0; // payments withheld from the pool (target > 0, rollover off, or ongoing charges)
        $totalInterest = 0.0;
        $totalCharged = 0.0;
        $payoffs = [];
        $firstPayments = [];
        $schedule = [];
        $focus = [];
        $deferredCharged = []; // debt id => postponed interest this run was charged
        $month = 0;

        while ($open->contains(fn ($d) => ! $d->done) && $month < self::MAX_MONTHS) {
            $month++;

            foreach ($open as $debt) {
                $debt->current_apr = $this->rateFor($debt, $month);
            }
            $ordered = $strategy === 'avalanche'
                ? $open->sortBy([['current_apr', 'desc'], ['balance', 'asc']])->values()
                : $snowballOrder;

            if ($month === 1) {
                $focus = $ordered->pluck('name')->all();
            }

            // Accrue interest at the rate in effect this month, then post the
            // month's new charges. The order is the month-grain convention this
            // class keeps throughout (see the promo charge-date rule): interest
            // accrues over the whole month on the *opening* balance, so a
            // charge made during the month earns nothing until the next one,
            // and the payment lands at the end.
            $monthInterest = 0.0;
            $recurringInterest = 0.0;
            $recurringCharge = 0.0;
            foreach ($ordered as $debt) {
                if ($debt->done) {
                    continue;
                }
                $opening = $debt->balance;
                $interest = $opening * $debt->current_apr / 1200;
                $debt->balance += $interest;
                $monthInterest += $interest;
                $recurringInterest += $interest;

                $debt->balance += $debt->charge;
                $recurringCharge += $debt->charge;

                if (! $debt->defers) {
                    continue;
                }

                if ($month <= $debt->promo_months) {
                    // Shadow accrual on the opening balance: what the promo is
                    // holding back rather than forgiving.
                    $debt->deferred += $opening * $debt->apr / 1200;
                } elseif ($month === $debt->promo_months + 1 && $debt->deferred > 0) {
                    // Still open the month after the promo, so all of it lands
                    // at once. A debt cleared during the promo was marked done
                    // at the foot of that month and never reaches this.
                    $debt->balance += $debt->deferred;
                    $monthInterest += $debt->deferred;
                    $deferredCharged[$debt->id] = round($debt->deferred, 2);
                    $debt->deferred = 0.0;
                }
            }
            $totalInterest += $monthInterest;
            $totalCharged += $recurringCharge;

            $available = $pool - $reserved;

            // Payments never cover what the balances take on: they only grow
            // (promo rates only ever step up to the regular APR, never down,
            // and a modeled charge is the same figure every month). Tested
            // against the *recurring* accrual, never the deferred posting —
            // that is a one-off charge, and treating a single spike as a
            // permanent condition would abandon a plan that recovers. Ongoing
            // charges are recurring by definition, so they belong on this side
            // of that distinction rather than with the deferred posting.
            if ($available <= $recurringInterest + $recurringCharge) {
                $gap = $recurringInterest + $recurringCharge - $available + 1;

                return $this->result($strategy, $pool, $committedTotal, [
                    'never_pays_off' => true,
                    'monthly_increase_needed' => round($gap, 2),
                    // The second lever, and usually the one the reader actually
                    // controls: paying more is not the only way out of a plan
                    // that never converges when part of what it is fighting is
                    // this month's spending. Capped at what is actually being
                    // charged — cutting more than that is not available, and
                    // past the cap the copy has to ask for both.
                    'charge_reduction_needed' => $recurringCharge > 0
                        ? round(min($recurringCharge, $gap), 2)
                        : null,
                    'payoffs' => array_values($payoffs),
                    'focus' => $focus,
                    'deferred_charged' => $deferredCharged,
                ]);
            }

            // Committed payments (minimum or pay-by requirement) first
            $monthPayments = [];
            $unused = 0.0;
            foreach ($ordered as $debt) {
                if ($debt->done) {
                    continue;
                }
                $payment = min($debt->committed, $debt->balance - $debt->target, $available);
                $debt->balance -= $payment;
                $available -= $payment;
                $unused += $debt->committed - $payment;
                $monthPayments[$debt->id] = $payment;
                if ($month === 1) {
                    $firstPayments[$debt->id] = $payment;
                }
            }

            // Rollover off: a debt clearing this month needs less than its
            // committed payment, and the rest leaves the plan now. $reserved
            // only takes over next month, so without this the difference would
            // cascade once, in the payoff month.
            if (! $rollover) {
                $available -= $unused;
            }

            // Remainder (extra + freed payments) cascades in strategy order,
            // never paying a debt below its balance target and skipping debts
            // cheaper than the cascade APR threshold
            foreach ($ordered as $debt) {
                if ($available <= 0.005) {
                    break;
                }
                if ($debt->done || $debt->balance - $debt->target <= 0) {
                    continue;
                }
                if ($debt->current_apr < $minCascadeApr) {
                    continue;
                }
                $payment = min($available, $debt->balance - $debt->target);
                $debt->balance -= $payment;
                $available -= $payment;
                $monthPayments[$debt->id] += $payment;
                if ($month === 1) {
                    $firstPayments[$debt->id] += $payment;
                }
            }

            $schedule[] = [
                'month' => $month,
                'date' => $today->copy()->addMonthsNoOverflow($month)->format('M Y'),
                'payments' => array_map(fn ($p) => round($p, 2), $monthPayments),
                'charges' => round($recurringCharge, 2),
            ];

            foreach ($ordered as $debt) {
                if ($debt->done || $debt->balance - $debt->target > 0.005) {
                    continue;
                }
                $debt->done = true;
                if ($debt->target > 0 || ! $rollover) {
                    // Target > 0: the remaining balance still needs its payment
                    // every month. Rollover off: the freed payment leaves the
                    // plan instead of cascading.
                    $reserved += $debt->committed;
                } elseif ($debt->charge > 0) {
                    // A card that reaches zero and is *still being charged* has
                    // not freed its whole payment: only the part that was
                    // reducing the balance. The rest now pays the card in full
                    // each month, which is what "paid off" means for a card
                    // still in use, so it stays reserved rather than cascading
                    // onto the next debt. Reserving the charge rather than
                    // min(charge, committed) is deliberate — someone charging
                    // more than their old minimum really does need more than
                    // their old minimum, and the pool has to say so.
                    $reserved += $debt->charge;
                }
                $payoffs[$debt->id] = [
                    'name' => $debt->name,
                    'month' => $month,
                    'date' => $today->copy()->addMonthsNoOverflow($month)->format('M Y'),
                    'monthly_payment' => round($firstPayments[$debt->id] ?? $debt->committed, 2),
                    'target' => round($debt->target, 2),
                ];
            }
        }

        if ($open->contains(fn ($d) => ! $d->done)) {
            return $this->result($strategy, $pool, $committedTotal, [
                'never_pays_off' => true,
                'payoffs' => array_values($payoffs),
                'focus' => $focus,
                'deferred_charged' => $deferredCharged,
            ]);
        }

        return $this->result($strategy, $pool, $committedTotal, [
            'deferred_charged' => $deferredCharged,
            'months' => $month,
            'debt_free_date' => $today->copy()->addMonthsNoOverflow($month)->format('M Y'),
            // What is still owed when the run ends: every debt with a balance target
            // finishes held at it (or at its own balance, if it started below), still
            // paying its committed amount. Non-zero means debt_free_date is the month
            // the *targets* were met, not the month the debts were cleared, and every
            // screen labels it so rather than calling it debt-free.
            'held_balance' => round((float) $debts->sum(function (DebtAccount $d) {
                $target = (float) ($d->balance_target ?? 0);

                return $target > 0 ? min((float) $d->balance, $target) : 0.0;
            }), 2),
            'total_interest' => round($totalInterest, 2),
            'total_paid' => round(array_sum(array_map(
                fn (array $m) => array_sum($m['payments']),
                $schedule,
            )), 2),
            // New spending added over the whole run. Deliberately *not* folded
            // into total_interest or total_paid: it is neither, and a total
            // that quietly absorbed it would flatter nothing but would make
            // "what this debt cost you" mean two different things depending on
            // whether charges were modeled. The same reasoning that keeps a
            // transfer fee out of total_interest (see the debt plans rule).
            'total_charged' => round($totalCharged, 2),
            'payoffs' => array_values($payoffs),
            'focus' => $focus,
            'schedule' => $schedule,
        ]);
    }

    /**
     * This month's interest at whatever rate is in effect right now — the
     * promo rate if one is active and unexpired, else the regular rate. The
     * same month-1 case rateFor() computes inside simulate(), exposed as a
     * live snapshot for callers that want today's number rather than a full
     * projection (DebtBudgetReconciler's interest-coverage check).
     */
    public function currentMonthInterest(DebtAccount $debt, ?Carbon $today = null): float
    {
        $today ??= UserClock::today();

        $promoMonths = $this->promoMonths($debt, $today);
        $rate = $promoMonths > 0 ? (float) ($debt->promo_apr_pct ?? 0) : (float) $debt->apr_pct;

        return round((float) $debt->balance * $rate / 1200, 2);
    }

    /**
     * Interest a deferred-interest promo would charge retroactively if this
     * debt is carried at its committed payment and is not cleared in time.
     * Zero when the payment does clear it, when there is no such promo, and
     * when the promo has expired (there is nothing left to be at risk of).
     *
     * Accrues from *today* forward only. For an offer being evaluated the
     * promo starts today and the figure is exact; for a promo already running
     * the app does not know what accrued before now — there is no promo start
     * date stored — so the answer is a floor rather than the whole exposure.
     * Say so wherever it is printed.
     */
    public function deferredInterestAtRisk(DebtAccount $debt, ?Carbon $today = null): float
    {
        $today ??= UserClock::today();

        $promoMonths = $this->promoMonths($debt, $today);
        if (! $debt->deferred_interest || $promoMonths === 0) {
            return 0.0;
        }

        $target = (float) ($debt->balance_target ?? 0);
        $required = $this->requiredPayment($debt, $target, $promoMonths, $today);
        $committed = max((float) $debt->minimum_payment, $required ?? 0);

        $balance = (float) $debt->balance;
        $deferred = 0.0;
        $charge = $debt->monthlyCharge();

        for ($month = 1; $month <= $promoMonths; $month++) {
            if ($balance - $target <= 0.005) {
                return 0.0;
            }
            $deferred += $balance * (float) $debt->apr_pct / 1200;
            $balance += $balance * (float) ($debt->promo_apr_pct ?? 0) / 1200;
            // Charges make the promo harder to clear in time, so they raise
            // what is retroactively at risk. Posted in simulate()'s slot.
            $balance += $charge;
            $balance -= min($committed, $balance - $target);
        }

        return $balance - $target > 0.005 ? round($deferred, 2) : 0.0;
    }

    /**
     * How much each active promotional rate lowers its debt's pay-by payment.
     * Only debts with both a pay-by date and an unexpired promo qualify, and
     * only when the promo actually lowers the committed amount.
     *
     * @param  Collection<int, DebtAccount>  $debts
     * @return array<int, array{id: int, name: string, committed: float, without_promo: float, delta: float}>
     */
    public function promoPayByRelief(Collection $debts, ?Carbon $today = null): array
    {
        $today ??= UserClock::today();

        return $debts
            ->filter(fn (DebtAccount $d) => $d->pay_by_date !== null
                && $d->hasPromo()
                && ! $d->promoExpired($today->copy()))
            ->map(function (DebtAccount $d) use ($today) {
                $target = (float) ($d->balance_target ?? 0);
                $minimum = (float) $d->minimum_payment;
                $withPromo = max($minimum, $this->requiredPayment($d, $target, $this->promoMonths($d, $today), $today) ?? 0);
                $withoutPromo = max($minimum, $this->requiredPayment($d, $target, 0, $today) ?? 0);

                return [
                    'id' => $d->id,
                    'name' => $d->name,
                    'committed' => round($withPromo, 2),
                    'without_promo' => round($withoutPromo, 2),
                    'delta' => round($withoutPromo - $withPromo, 2),
                ];
            })
            ->filter(fn (array $row) => $row['delta'] > 0)
            ->values()
            ->all();
    }

    /**
     * Balance owed on January 1 of each calendar year, amortizing this debt
     * standalone (no cascading payments from other debts). The committed
     * payment is the minimum — or the pay-by requirement if larger — and the
     * promotional APR is honored while it lasts. A balance target is a floor:
     * the balance holds there once reached. The first key is today's year at
     * the current balance; after a full payoff the series stops (missing
     * later years read as zero).
     *
     * @return array<int, float>
     */
    public function yearStartBalances(DebtAccount $debt, ?Carbon $today = null): array
    {
        $today ??= UserClock::today();

        // The opening entry is the *stored* balance, unclamped, where every
        // later one is floored at the target. That asymmetry is original and
        // deliberate: today's figure is a fact about the debt, and a balance
        // already sitting under its own target should be reported as it is
        // rather than lifted to meet it.
        $balances = [$today->year => round((float) $debt->balance, 2)];

        $this->walk($debt, $today, self::MAX_MONTHS, function (Carbon $cursor, float $balance) use (&$balances) {
            if ($cursor->month === 1) {
                $balances[$cursor->year] = round($balance, 2);
            }
        });

        return $balances;
    }

    /**
     * What this debt would owe `$months` after `$from`, left alone.
     *
     * The balance-check-in's suggestion for an **unlinked** debt: the reader
     * last confirmed a figure on some date and has presumably been paying the
     * minimum since, so this is the app stating what its own model implies
     * rather than asking them to work it out. It is offered beside the stored
     * figure and can be typed over — nothing here is written by the app on its
     * own, which is the charge-basis rule's "re-basing is an explicit act"
     * applied to the balance.
     *
     * Anchored on `$from` rather than on today, and that is the whole point:
     * promoMonths() and requiredPayment() both measure from the anchor, so a
     * promo that lapsed two months after the last confirmation is honored for
     * exactly those two months and not a month more.
     */
    public function balanceAfterMonths(DebtAccount $debt, Carbon $from, int $months): float
    {
        return round($this->walk($debt, $from, max(0, min($months, self::MAX_MONTHS))), 2);
    }

    /**
     * One debt, amortized forward month by month on its own.
     *
     * The shared arithmetic behind yearStartBalances() and balanceAfter(), and
     * shared rather than copied for the reason the charge forecast already
     * records: a linked insurance line item reads the year series, so a second
     * walk that posted interest or charges a shade differently would have one
     * card owing two different figures on two screens.
     *
     * `$sample` is handed the cursor and the balance at the *end* of each
     * month, floored at the target; the return is the balance where the walk
     * stopped. Deliberately separate from simulate(), which is a whole-plan
     * walk with cascading payments — this one never sees another debt.
     */
    private function walk(DebtAccount $debt, Carbon $from, int $maxMonths, ?callable $sample = null): float
    {
        $target = (float) ($debt->balance_target ?? 0);
        $promoMonths = $this->promoMonths($debt, $from);
        $required = $this->requiredPayment($debt, $target, $promoMonths, $from);
        $committed = max((float) $debt->minimum_payment, $required ?? 0);

        $balance = (float) $debt->balance;
        $defers = (bool) $debt->deferred_interest && $promoMonths > 0;
        $deferred = 0.0;
        $charge = $debt->monthlyCharge();

        $cursor = $from->copy()->startOfMonth();
        for ($month = 1; $month <= $maxMonths; $month++) {
            if ($balance - $target > 0.005) {
                $rate = $month <= $promoMonths ? (float) ($debt->promo_apr_pct ?? 0) : (float) $debt->apr_pct;
                $opening = $balance;
                $balance += $balance * $rate / 1200;

                // Ongoing charges, in the same slot simulate() posts them —
                // after interest on the opening balance, before the payment.
                // A linked insurance line item reads this series, so leaving it
                // out would have the same card owing two different figures on
                // two screens.
                $balance += $charge;

                // Same deferral the simulation applies, so a linked insurance
                // line item reads the balance this debt actually carries.
                if ($defers) {
                    if ($month <= $promoMonths) {
                        $deferred += $opening * (float) $debt->apr_pct / 1200;
                    } elseif ($month === $promoMonths + 1 && $deferred > 0) {
                        $balance += $deferred;
                        $deferred = 0.0;
                    }
                }

                $balance -= min($committed, $balance - $target);
            }

            $cursor->addMonth();

            if ($sample !== null) {
                $sample($cursor, max($balance, $target));
            }

            if ($balance - $target <= 0.005 && $target <= 0) {
                break;
            }
        }

        return max($balance, $target);
    }

    /**
     * Number of leading simulation months the promotional rate covers.
     *
     * Month m is *charged* at today + m months: interest accrues over the whole
     * month on the opening balance and the payment lands at the end of it, which
     * is also the date the schedule labels the row with. So the promo covers
     * month m exactly while today + m ≤ promo_ends_on, and a promo ending inside
     * month m does not cover it — the charge falls after the promo lapsed.
     *
     * This used to read `1 + floor(...)`, on the opposite convention that month m
     * accrues at today + (m − 1). That disagreed with requiredPayment() below,
     * which floors the pay-by window with no such +1, and the mismatch was
     * visible on screen: with promo_ends_on on or after pay_by_date the promo
     * always covered the entire pay-by window *plus a spare month*, so a debt
     * paid past its promo end still reported no interest at all.
     */
    private function promoMonths(DebtAccount $debt, Carbon $today): int
    {
        if (! $debt->hasPromo() || $debt->promoExpired($today->copy())) {
            return 0;
        }

        return $this->chargesThrough($today, $debt->promo_ends_on);
    }

    /**
     * How many monthly charge dates fall on or before `$end`: the largest m with
     * today + m months ≤ end, counted without overflow as the schedule is.
     *
     * diffInMonths() alone is one short from the 29th, 30th or 31st to the last
     * day of a shorter month. It reads December 29 to February 28 as under two
     * months, though the second payment falls on February 28, which doubled the
     * payment a pay-by date asked for.
     */
    private function chargesThrough(Carbon $today, Carbon $end): int
    {
        $from = $today->copy()->startOfDay();
        $months = (int) floor($from->diffInMonths($end));

        return $from->copy()->addMonthsNoOverflow($months + 1)->lte($end) ? $months + 1 : $months;
    }

    /** Annual rate (in %) in effect for the given simulation month. */
    private function rateFor(object $debt, int $month): float
    {
        return $month <= $debt->promo_months ? $debt->promo_apr : $debt->apr;
    }

    /**
     * What this debt's payoff constraints actually demand of it each month —
     * the figure the edit-debt modal prints while the fields are being typed.
     *
     * It exists so the modal cannot disagree with the engine: `committed` is
     * assembled here by the same max(minimum, required) that simulate() commits,
     * rather than being re-derived in JS from a rate step this class spent a
     * whole rule getting right (the promo charge-date rule). The debt may be
     * unsaved — nothing here touches the database.
     *
     * `required` is null when there is no pay-by date, and that null is the
     * whole difference between the two constraints: a balance target on its own
     * never raises a payment, it only stops one early.
     *
     * @return array{target: float, minimum: float, required: float|null, committed: float, promo_months: int}
     */
    public function payByRequirement(DebtAccount $debt, ?Carbon $today = null): array
    {
        $today ??= UserClock::today();

        $target = (float) ($debt->balance_target ?? 0);
        $promoMonths = $this->promoMonths($debt, $today);
        $required = $this->requiredPayment($debt, $target, $promoMonths, $today);
        $minimum = (float) $debt->minimum_payment;

        return [
            'target' => round($target, 2),
            'minimum' => round($minimum, 2),
            'required' => $required === null ? null : round($required, 2),
            'committed' => round(max($minimum, $required ?? 0), 2),
            'promo_months' => $promoMonths,
        ];
    }

    /**
     * What this debt costs each month as simulate() would commit it today:
     * `max(minimum, required)` from payByRequirement(), clamped at the balance
     * the way DebtAccount::effectiveMinimumPayment() clamps a stale minimum.
     *
     * The one answer to "what is this debt costing?" for anything that moves
     * the debt elsewhere — a balance transfer's fallback payment and the
     * placeholders that preview it — so a source on a pay-by deadline is
     * carried at the payment its deadline needs rather than at its bare
     * minimum. Query-free, like the rest of this class.
     */
    public function committedPayment(DebtAccount $debt, ?Carbon $today = null): float
    {
        return round(min(
            $this->payByRequirement($debt, $today)['committed'],
            max(0.0, (float) $debt->balance),
        ), 2);
    }

    /**
     * Constant monthly payment that brings the balance down to the target by
     * the pay-by date, accounting for the promo-to-regular rate change.
     * Solves B·Π(1+rᵢ) − P·Σₖ Πⱼ₌ₖ₊₁(1+rⱼ) = target for P.
     *
     * An ongoing monthly charge C enters that recurrence exactly where a
     * payment does and with the opposite sign — simulate() posts it after
     * interest and before the payment, so each month reads
     * B ← B·r + C − P. Carrying C through the same sum gives
     * B·Π(r) + C·Σₖ Πⱼ₌ₖ₊₁(r) − P·Σₖ Πⱼ₌ₖ₊₁(r) = target, and the two sums are
     * the same Σ, so the whole of C's effect is to raise the required payment
     * by C. That is why it is added at the end rather than threaded through the
     * loop: not a shortcut, the algebra collapses.
     */
    private function requiredPayment(DebtAccount $debt, float $target, int $promoMonths, Carbon $today): ?float
    {
        if ($debt->pay_by_date === null) {
            return null;
        }

        $months = max(1, $this->chargesThrough($today, $debt->pay_by_date));

        $growth = 1.0;
        $paySum = 0.0;
        for ($m = 1; $m <= $months; $m++) {
            $rate = 1 + ($m <= $promoMonths ? (float) $debt->promo_apr_pct : (float) $debt->apr_pct) / 1200;
            $growth *= $rate;
            $paySum = $paySum * $rate + 1;
        }

        $payment = ((float) $debt->balance * $growth - $target) / $paySum + $debt->monthlyCharge();

        return $payment > 0 ? ceil($payment * 100) / 100 : 0.0;
    }

    /**
     * A result's payoffs in the order the extra goes to them, each still
     * carrying the date it clears.
     *
     * `payoffs` is the order the debts *finish* in, and that is not the order
     * a reader is told to pay them in: on minimums alone a $250/mo car loan at
     * 6% clears before a $90/mo card at 22%, while every dollar past the
     * minimums goes to the card. A list read top-down as "pay this one first"
     * has to be in `focus` order, so this is the one place that re-sorts it.
     * Names are unique per user, which is what makes the name a safe key; a
     * payoff `focus` does not name (there are none today, both come off the
     * same open set) keeps its place at the end rather than vanishing.
     */
    public static function ranked(array $result): array
    {
        $rank = array_flip($result['focus'] ?? []);
        $payoffs = $result['payoffs'] ?? [];

        usort($payoffs, fn (array $a, array $b) => ($rank[$a['name']] ?? PHP_INT_MAX) <=> ($rank[$b['name']] ?? PHP_INT_MAX));

        return $payoffs;
    }

    private function result(string $strategy, float $pool, float $committedTotal, array $overrides): array
    {
        return $overrides + [
            'strategy' => $strategy,
            'never_pays_off' => false,
            'monthly_increase_needed' => null,
            'charge_reduction_needed' => null,
            'months' => null,
            'debt_free_date' => null,
            'held_balance' => 0.0,
            'total_interest' => null,
            'total_paid' => null,
            'total_charged' => 0.0,
            'payoffs' => [],
            // The first month's ranking: which debt the strategy puts anything
            // past the minimums toward *now*. Not `payoffs`, which is the order
            // the debts finish in — a small low-rate loan can finish before the
            // card the extra is going to.
            'focus' => [],
            'schedule' => [],
            'deferred_charged' => [],
            'monthly_total' => round($pool, 2),
            // What these debts actually require before a dollar of extra or
            // pool-above-minimum enters the picture: every debt's own minimum,
            // or its pay-by requirement where that is larger. The figure a
            // "monthly amount for debt" can never usefully be set below, since
            // $pool is floored at it regardless of what gets typed.
            'committed_total' => round($committedTotal, 2),
        ];
    }
}
