<?php

namespace App\Services;

use App\DebtPlanning\PlanContext;
use App\Enums\OfferKind;
use App\Enums\PaymentTier;
use App\Models\DebtAccount;
use App\Support\PaymentAffordability;
use App\Support\PaymentCapacity;
use App\Support\TransferOfferVerdict;
use App\Support\UserClock;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * "I have a 0% offer with a 5% fee — is it worth it?", answered along the whole
 * payment axis rather than at two points on it.
 *
 * The engine behind /debt-advisor/transfer-analyzer. It runs the same
 * DebtPlanProjector over *transient* plans, so there is one engine and the
 * quick answer cannot drift from the saved one, and it is scoped to **the debts
 * the offer actually touches** — the rest of the portfolio stays out, because it
 * would move every figure for reasons unrelated to the offer.
 *
 * That scope used to be a single debt, and the wording of the rule with it. It
 * was never the guarantee: both products this page serves are multi-debt in
 * practice — a consolidation loan is several debts becoming one by definition,
 * and one 0% offer routinely clears three cards — and the plan-action layer has
 * taken a *list* of sources since the multi-debt action rule landed. What the
 * scoping rule protects against is simulating the **untouched remainder**;
 * simulating the debts the offer moves *is* the offer. So the selection is a
 * list, and everything outside it is still absent.
 *
 * Three things here are load-bearing.
 *
 * **The payment is driven by the plan's pool, not by overwriting minimums.**
 * DebtPayoffCalculator's $pool is an absolute monthly figure floored at the
 * committed total, which is exactly the invariant this tool needs: *both
 * courses are paid the same each month*. Overwriting each debt's minimum
 * happened to satisfy that while a course could only ever contain one debt; a
 * partial transfer leaves two, and two debts each carrying the whole payment as
 * a minimum would silently compare a $340/mo course against a $680/mo one. That
 * is the seam the selection widened rather than broke.
 *
 * **The pool is a floor's hostage, so ask what was really paid.** simulate()
 * raises a pool below what a course commits, without saying so. An offer that
 * needs more than today's payment (a loan's contract, usually) was therefore
 * run at its own figure and printed under today's, and the verdict subtracted
 * one from the other: "saves $5,783" for an offer that saves $1,982 at any one
 * payment. `least_payment` is what the offer really takes, and everything the
 * verdict says is read there, on both sides.
 *
 * **Every point on the curve is a real simulation.** The grid is sampled server
 * side and the slider is quantized to it, so nothing printed is interpolated
 * between two projections. The payments whose figures actually get printed —
 * today's payment, the clearing payment, the budget ceiling — are inserted into
 * the grid as exact samples rather than rounded onto it.
 *
 * **A course can be unavailable without never paying off.** A loan has a
 * contractual payment; below it the course does not exist, which is a different
 * statement from "at this payment the balance never clears". Both render as a
 * null value, and `available_from` is what tells them apart.
 */
class OfferAnalyzer
{
    /** The sampling budget, which belongs to the axis this page draws on. */
    public const MAX_POINTS = PaymentAxis::MAX_POINTS;

    /** As many balances as one offer may name, matching BalanceTransfer's own cap. */
    public const MAX_SOURCES = 12;

    public function __construct(
        private PaymentAxis $axis,
        private DebtPayoffCalculator $calculator = new DebtPayoffCalculator,
    ) {}

    /**
     * What the ticked balances cost each month today, as the engine commits it:
     * a debt on a pay-by deadline costs what the deadline needs, not its bare
     * minimum. The figure "what you pay now" names, so the stay course is
     * really run at it.
     *
     * @param  Collection<int, DebtAccount>  $selected
     */
    public function currentPayment(Collection $selected, ?Carbon $today = null): float
    {
        $today ??= UserClock::today();

        return round((float) $selected->sum(
            fn (DebtAccount $d) => $this->calculator->committedPayment($d, $today),
        ), 2);
    }

    /**
     * @param  Collection<int, DebtAccount>  $selected  the balances the offer would move
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public function analyze(
        Collection $selected,
        array $input,
        PaymentCapacity $capacity,
        ?float $selectedPayment = null,
        ?Carbon $today = null,
    ): array {
        $today ??= UserClock::today();
        $kind = OfferKind::from($input['offer_kind'] ?? OfferKind::BalanceTransfer->value);

        $e = $this->evaluate($selected, $input, $kind, $today);

        // A lump sum is money the user holds, so it cannot also fund the
        // monthly payment — reserving it here is what stops the bands spending
        // the same savings twice.
        $capacity = $capacity->withSavingsReserved($e['lump']);

        $curve = $this->curve(
            $e['ordered'],
            $e['courses'],
            $capacity,
            $e['current_payment'],
            $e['clearing_payment'],
            $e['cap'],
            $today,
        );
        $bestMove = $this->bestMove($curve, $e['stay_now'], $kind);

        $affordability = PaymentAffordability::of(
            $capacity,
            $e['higher_payment'],
            $e['stay_more']['months'] ?? $e['offer_more']['months'] ?? null,
        );

        $curve['selected'] = $this->selectedIndex($curve, $selectedPayment, $bestMove);

        $fee = round((float) $e['offer_least']['fees'], 2);

        return [
            'debts' => $e['ordered'],
            'sources' => $e['sources'],
            'kind' => $kind,
            'fee' => $fee,
            'lump_sum' => $e['lump'],
            'moved' => $e['moved'],
            'credit_limit' => $e['limit'],
            'left_behind' => $this->leftBehind($e['sources']),
            'current_payment' => $e['current_payment'],
            'higher_payment' => round($e['higher_payment'], 2),
            'payment_differs' => $e['higher_payment'] > $e['current_payment'] + 0.005,
            // The least the offer can be paid, or today's payment where that
            // covers it. When it is more, `transfer_now` is null: there is no
            // such course at today's payment, and `stay_least`/`transfer_least`
            // are the pair the verdict compares.
            'least_payment' => $e['least_payment'],
            'needs_more' => $e['needs_more'],
            'stay_least' => $e['stay_least'],
            'transfer_least' => $e['offer_least'],
            'stay_now' => $e['stay_now'],
            'stay_more' => $e['stay_more'],
            // The 2x2's own key names predate a second offer kind; they are the
            // grid's columns, not the product's name.
            'transfer_now' => $e['offer_now'],
            'transfer_more' => $e['offer_more'],
            // Across a selection this is still one question — how many months of
            // interest the fee costs — so it is asked of the whole of it. The
            // balance-weighted rate makes total x rate the sum of the debts' own
            // monthly interest, which is the figure the phrase actually means.
            'fee_in_months' => TransferOfferVerdict::feeInMonthsOfInterest(
                $this->totalBalance($e['ordered']),
                $this->weightedApr($e['ordered']),
                $fee,
            ),
            'verdict' => $this->verdict($e, $fee, $affordability, $kind),
            'affordability' => $affordability,
            'capacity' => $capacity,
            'curve' => $curve,
            'best_move' => $bestMove,
            'selected_payment' => $curve['points'][$curve['selected']] ?? $e['current_payment'],
        ];
    }

    /**
     * The same offer held up against each debt the reader did *not* tick, one
     * row each.
     *
     * This does **not** breach the scoping rule. That rule exists because
     * simulating the rest of the portfolio *alongside* would move every figure
     * for reasons unrelated to the offer; these are N separate isolated
     * analyzes placed side by side, with no cross-debt interaction at all. The
     * offer arrives attached to a card rather than to a debt, so "which of mine
     * should I move?" is a question the reader actually has — and it is the
     * question a selection sharpens rather than answers, which is why each row
     * offers to *join* the selection rather than reporting a joint figure it
     * did not compute.
     *
     * The lump sum is deliberately dropped here — it is money for one decision,
     * not a property of the offer being shopped around.
     *
     * @param  Collection<int, DebtAccount>  $debts
     * @param  Collection<int, DebtAccount>  $selected
     * @param  array<string, mixed>  $input
     * @return array<int, array<string, mixed>>
     */
    public function againstEachDebt(
        Collection $debts,
        Collection $selected,
        array $input,
        ?Carbon $today = null,
    ): array {
        $today ??= UserClock::today();
        $kind = OfferKind::from($input['offer_kind'] ?? OfferKind::BalanceTransfer->value);
        $taken = $selected->pluck('id')->all();

        return $debts
            ->reject(fn (DebtAccount $d) => in_array($d->id, $taken, true))
            ->map(function (DebtAccount $debt) use ($input, $kind, $today) {
                $scoped = [
                    'sources' => [['debt_id' => $debt->id, 'amount' => null]],
                    'lump_sum' => 0,
                ] + $input;

                $e = $this->evaluate(collect([$debt]), $scoped, $kind, $today);
                $fee = round((float) $e['offer_least']['fees'], 2);
                $stayCost = $e['stay_least']['total_cost'];
                $offerCost = $e['offer_least']['total_cost'];

                $verdict = $this->verdict($e, $fee, null, $kind);

                return [
                    'id' => $debt->id,
                    'name' => $debt->name,
                    'balance' => round((float) $debt->balance, 2),
                    'apr_pct' => (float) $debt->apr_pct,
                    'payment' => $e['current_payment'],
                    // Both costs are read at this one payment.
                    'least_payment' => $e['least_payment'],
                    'needs_more' => $e['needs_more'],
                    'fee' => $fee,
                    'moved' => $e['moved'],
                    'left_behind' => round((float) array_sum(array_column($e['sources'], 'left_behind')), 2),
                    'stay_cost' => $stayCost,
                    'offer_cost' => $offerCost,
                    'saving' => $stayCost === null || $offerCost === null
                        ? null
                        : round($stayCost - $offerCost, 2),
                    'tone' => $verdict->tone,
                    'headline' => $verdict->headline,
                ];
            })
            ->values()
            ->all();
    }

    /**
     * The verdict on an evaluated offer, both courses read at the one payment
     * the offer can really be paid.
     *
     * @param  array<string, mixed>  $e  evaluate()'s answer
     */
    private function verdict(
        array $e,
        float $fee,
        ?PaymentAffordability $affordability,
        OfferKind $kind,
    ): TransferOfferVerdict {
        return TransferOfferVerdict::make(
            $e['stay_least']['total_cost'],
            $e['offer_least']['total_cost'],
            $e['stay_more']['total_cost'],
            $e['offer_more']['total_cost'],
            $fee,
            $e['offer_least']['deferred_at_risk'],
            $affordability,
            $kind,
            $e['needs_more'] ? $e['least_payment'] : null,
            $e['current_payment'],
        );
    }

    /**
     * Everything the offer implies about a selection, in one place.
     *
     * Shared by analyze() and againstEachDebt() rather than written twice: a
     * row in the per-debt table is the same question asked of a selection of
     * one, and the moment the two computed it separately they would start
     * disagreeing about the fee.
     *
     * @param  Collection<int, DebtAccount>  $selected
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    private function evaluate(
        Collection $selected,
        array $input,
        OfferKind $kind,
        Carbon $today,
    ): array {
        $lump = round(max(0, (float) ($input['lump_sum'] ?? 0)), 2);
        $limit = $this->creditLimit($input, $kind);
        $sources = $this->sources($selected, $input, $lump, $today);

        if ($limit !== null) {
            $sources = $this->underLimit($sources, $this->roomUnder($limit, $input));
        }

        $ordered = collect(array_column($sources, 'debt'));

        $moved = round((float) array_sum(array_column($sources, 'moved')), 2);
        $fee = $this->feeOn($moved, $input);
        $courses = array_map(
            fn (array $course) => $course + ['settings' => ['high_interest_apr' => $input['high_interest_apr'] ?? null]],
            $this->courses($sources, $input, $kind, $moved, $fee),
        );

        $currentPayment = $this->currentPayment($ordered, $today);
        $clearingPayment = $this->offerPayment($kind, $input, $sources, $moved, $fee);

        // Asked for today's payment and read back: the engine raises a pool
        // the course's own commitments do not fit in, so what comes back is
        // the least this offer can be paid.
        $offerLeast = $this->project($ordered, $courses[1], $currentPayment, $today);
        $needsMore = $offerLeast['monthly_total'] > $currentPayment + 0.005;
        $leastPayment = $needsMore ? round($offerLeast['monthly_total'], 2) : $currentPayment;
        $higherPayment = max($leastPayment, $clearingPayment);

        $stayNow = $this->project($ordered, $courses[0], $currentPayment, $today);

        return [
            'lump' => $lump,
            'limit' => $limit,
            'sources' => $sources,
            'ordered' => $ordered,
            'moved' => $moved,
            'fee' => $fee,
            'courses' => $courses,
            'current_payment' => $currentPayment,
            'clearing_payment' => $clearingPayment,
            'higher_payment' => $higherPayment,
            'least_payment' => $leastPayment,
            'needs_more' => $needsMore,
            // Nothing above "clear the whole thing this month" is a payment
            // level worth plotting.
            'cap' => round((float) array_sum(array_column($sources, 'after_lump')) + $fee, 2),
            // The 2x2 stays four full projections of its own rather than being
            // read off the curve. Its cells print keys the sampled points
            // deliberately drop (never_pays_off), and the verdict paragraph is
            // pinned against this table — decoupling them is what keeps that
            // pin meaningful.
            'stay_now' => $stayNow,
            'offer_now' => $needsMore ? null : $offerLeast,
            'stay_least' => $needsMore
                ? $this->project($ordered, $courses[0], $leastPayment, $today)
                : $stayNow,
            'offer_least' => $offerLeast,
            'stay_more' => $this->project($ordered, $courses[0], $higherPayment, $today),
            'offer_more' => $this->project($ordered, $courses[1], $higherPayment, $today),
        ];
    }

    /**
     * The ticked balances, in the order the plan would pay them, each carrying
     * its share of the lump sum and what the offer would move off it.
     *
     * **The lump sum is apportioned rather than aimed.** It used to come off the
     * one debt on the page, which needs no rule; across a selection it has to
     * land somewhere, and "somewhere" is whichever debt the plan's strategy
     * would have paid next — PlanContext::order(), the same ordering a lump
     * sum's own spill already follows, rather than a second definition of
     * avalanche written here. The split is invisible on the *offer* course,
     * which moves the same total however the cash was divided; it is the stay
     * column it decides, and paying the cheapest debt down first there would
     * quietly flatter the alternative the reader is being asked to reject.
     *
     * A requested amount of null means "all of it", which is read against the
     * post-lump balance for the same reason the lump goes first: the fee is a
     * percentage of what moves.
     *
     * @param  Collection<int, DebtAccount>  $selected
     * @param  array<string, mixed>  $input
     * @return array<int, array<string, mixed>>
     */
    private function sources(Collection $selected, array $input, float $lump, Carbon $today): array
    {
        $requested = [];

        foreach ($input['sources'] ?? [] as $row) {
            $requested[(int) $row['debt_id']] = ($row['amount'] ?? null) === null
                ? null
                : (float) $row['amount'];
        }

        $spare = $lump;
        $sources = [];

        foreach ((new PlanContext($today))->order($selected) as $debt) {
            $balance = round((float) $debt->balance, 2);
            $share = round(min($spare, $balance), 2);
            $spare = round($spare - $share, 2);

            $afterLump = round($balance - $share, 2);
            $want = $requested[$debt->id] ?? null;

            $sources[] = [
                'debt' => $debt,
                'requested' => $want,
                'lump' => $share,
                'after_lump' => $afterLump,
                'moved' => $want === null
                    ? $afterLump
                    : round(max(0.0, min($want, $afterLump)), 2),
                // Set by underLimit() when the new card's limit, not the
                // reader, decided how much of this balance moves.
                'capped' => false,
                'left_behind' => 0.0,
            ];
        }

        return $sources;
    }

    /**
     * The two courses, as lists of transient plan actions.
     *
     * The lump sum is prepended to **both**, not just to the offer. Money the
     * user holds can be spent either way, and charging it only to the
     * alternative would flatter the offer exactly as omitting the fee would —
     * the fee rule's reasoning, applied to the other side of the ledger.
     *
     * It also goes *before* the transfer, because the fee is a percentage of
     * what moves, so paying down first is the cheaper ordering and the tool
     * should model the cheaper one.
     *
     * @param  array<int, array<string, mixed>>  $sources
     * @param  array<string, mixed>  $input
     * @return array<int, array<string, mixed>>
     */
    private function courses(array $sources, array $input, OfferKind $kind, float $moved, float $fee): array
    {
        $lumpTargets = $this->targets($sources, 'lump');

        $lumpAction = $lumpTargets === []
            ? []
            : [['type' => 'lump_sum', 'params' => ['targets' => $lumpTargets]]];

        $offerActions = match ($kind) {
            OfferKind::BalanceTransfer => [
                ['type' => 'balance_transfer', 'params' => $this->transferParams($input, $sources)],
            ],
            OfferKind::ConsolidationLoan => [
                ['type' => 'new_debt', 'params' => [
                    'name' => $input['name'] ?: 'Consolidation loan',
                    'balance' => $moved,
                    'apr_pct' => (float) ($input['goto_apr_pct'] ?? 0),
                    'minimum_payment' => $this->loanPayment($moved, $fee, $input),
                    'fee' => $fee,
                ]],
                // The proceeds pay the debts down. Two actions rather than one,
                // which is what ROADMAP's "consolidation as one action" would
                // be sugar over — and the reason that item closed from the
                // other end is exactly that this lump sum takes a list.
                ['type' => 'lump_sum', 'params' => ['targets' => $this->targets($sources, 'moved')]],
            ],
        };

        return [
            ['key' => 'stay', 'label' => 'Stay where you are', 'slot' => 1, 'actions' => $lumpAction],
            ['key' => 'offer', 'label' => $kind->courseLabel(), 'slot' => 2,
                'actions' => array_merge($lumpAction, $offerActions)],
        ];
    }

    /**
     * A lump sum's targets, dropping the debts a given pass spends nothing on:
     * LumpSum requires every target it is given to carry a positive amount, so
     * a zero row would fail validation on the saved plan rather than read as a
     * no-op.
     *
     * @param  array<int, array<string, mixed>>  $sources
     * @return array<int, array<string, mixed>>
     */
    private function targets(array $sources, string $field): array
    {
        $targets = [];

        foreach ($sources as $source) {
            if ($source[$field] > 0.005) {
                $targets[] = ['debt_id' => $source['debt']->id, 'amount' => round($source[$field], 2)];
            }
        }

        return $targets;
    }

    /**
     * One projection: this selection alone, at this monthly outlay, with the
     * course's actions applied. The collection handed in is the whole of what
     * scopes this analyzer — see the transfer-analyzer rule; PaymentAxis owns
     * the transient plan it is run through.
     *
     * @param  Collection<int, DebtAccount>  $debts
     * @param  array<string, mixed>  $course  from courses()
     * @return array<string, mixed>
     */
    private function project(Collection $debts, array $course, float $payment, Carbon $today): array
    {
        return $this->axis->project($this->payingDown($debts), $course['actions'], $payment, $today, $course['settings']);
    }

    /**
     * The balances as debts to pay down, whatever they are kept to elsewhere:
     * here the reader is asking what paying this much on them would do.
     *
     * @param  Collection<int, DebtAccount>  $debts
     * @return Collection<int, DebtAccount>
     */
    private function payingDown(Collection $debts): Collection
    {
        return $debts->map(fn (DebtAccount $debt) => (clone $debt)->setAttribute('regular_payment_only', false));
    }

    /**
     * The whole payment axis: the grid, one sampled series per course, the
     * funding bands and the markers.
     *
     * Everything here beyond the offer's own two anchors is PaymentAxis's, so
     * this page and the Overview's portfolio curve are drawn by one engine.
     * Note what is *not* passed: a floor. It used to be the debt's
     * `minimum_payment`, which ignores a pay-by date and so drew the leftmost
     * points from a payment the calculator silently raises; the axis now asks
     * the engine for it instead.
     *
     * @param  Collection<int, DebtAccount>  $debts
     * @param  array<int, array<string, mixed>>  $courses
     * @return array<string, mixed>
     */
    private function curve(
        Collection $debts,
        array $courses,
        PaymentCapacity $capacity,
        float $currentPayment,
        float $clearingPayment,
        float $cap,
        Carbon $today,
    ): array {
        return $this->axis->build(
            $this->payingDown($debts),
            $courses,
            $capacity,
            $cap,
            [
                'anchors' => [$clearingPayment],
                // The axis has to *reach* what the offer asks for, or the
                // marker naming it falls off the right-hand edge.
                'reach' => [$clearingPayment],
                'current_payment' => $currentPayment,
                'markers' => [[
                    'key' => 'clearing',
                    'payment' => round($clearingPayment, 2),
                    'label' => 'What the offer asks for',
                ]],
                'crossover_label' => 'The two swap here',
            ],
            $today,
        );
    }

    /**
     * The best move the user can actually pay for.
     *
     * Only funded() tiers are considered, which excludes the savings band on
     * purpose: the band still shows a drawdown and the readout still describes
     * it, but calling one *best* would be the instruction the debt-savings
     * contact rule declines to issue. Total cost falls with payment for a fixed
     * course, so the answer is almost always the highest funded payment — the
     * informative half is which course wins there.
     *
     * Two savings, because two things changed. `saved_vs_same_payment` sets the
     * course against staying put at its own payment, which is what the offer is
     * worth. `saved_vs_today` sets it against today's payment as well, so most
     * of it is usually the reader paying more, and it is never the offer's.
     *
     * @param  array<string, mixed>  $curve
     * @param  array<string, mixed>  $stayNow
     * @return array<string, mixed>|null
     */
    private function bestMove(array $curve, array $stayNow, OfferKind $kind): ?array
    {
        // Without a budget there is nothing to be best *within*. Every payment
        // at or below the minimums still reads as DebtBudget — the floor is
        // trivially "covered" — so without this guard a blind capacity produces
        // a confident "the most your budget covers is $150/mo" from a budget
        // that said nothing at all.
        if ($curve['capacity']['blind']) {
            return null;
        }

        $best = null;

        foreach ($curve['points'] as $i => $payment) {
            if (! PaymentTier::from($curve['tiers'][$i])->funded()) {
                continue;
            }

            foreach ($curve['series'] as $s) {
                $value = $s['values'][$i];

                if ($value === null || $value['total_cost'] === null) {
                    continue;
                }

                // Highest funded payment wins; at one payment the cheaper
                // course wins; on a tie, staying put — no fee, no deadline and
                // no new account is worth something the arithmetic cannot see.
                $better = $best === null
                    || $payment > $best['payment'] + 0.005
                    || ($payment >= $best['payment'] - 0.005
                        && $value['total_cost'] < $best['total_cost'] - 0.005);

                if ($better) {
                    $best = [
                        'course' => $s['key'],
                        'label' => $s['label'],
                        'index' => $i,
                        'payment' => round($payment, 2),
                        'total_cost' => $value['total_cost'],
                        'months' => $value['months'],
                        'debt_free_date' => $value['debt_free_date'],
                        'held_balance' => $value['held_balance'] ?? 0.0,
                    ];
                }
            }
        }

        if ($best === null) {
            return null;
        }

        // The same sampled point on the stay line, so both costs are read at one
        // payment. Null when staying put never pays off even there.
        $stay = collect($curve['series'])->firstWhere('key', 'stay');
        $best['stay_cost_same_payment'] = $stay['values'][$best['index']]['total_cost'] ?? null;
        $best['saved_vs_same_payment'] = $best['stay_cost_same_payment'] === null
            ? null
            : round($best['stay_cost_same_payment'] - $best['total_cost'], 2);

        $best['kind'] = $kind->value;
        $best['saved_vs_today'] = $stayNow['total_cost'] === null
            ? null
            : round($stayNow['total_cost'] - $best['total_cost'], 2);

        $crossover = collect($curve['markers'])->firstWhere('key', 'crossover');
        $best['crossover_payment'] = $crossover['payment'] ?? null;

        return $best;
    }

    /**
     * Where the slider opens. The best affordable move by default, so the page
     * leads with an answer the reader can act on rather than with their status
     * quo; today's payment when there is no such answer.
     *
     * @param  array<string, mixed>  $curve
     * @param  array<string, mixed>|null  $bestMove
     */
    private function selectedIndex(array $curve, ?float $selectedPayment, ?array $bestMove): int
    {
        if ($selectedPayment !== null) {
            return $this->axis->selectedIndex($curve['points'], $selectedPayment);
        }

        return $bestMove['index'] ?? 0;
    }

    /**
     * The offer as a BalanceTransfer's params.
     *
     * `sources` is the list spelling, which is now the only one this class
     * writes — the scalar `from_debt_id`/`amount` pair stays readable for rows
     * stored before the selection landed.
     *
     * **No `minimum_payment` is posted.** The new card's payment is what the
     * balances that move already cost each month, and BalanceTransfer::split()
     * already falls back to exactly that. Naming it here would be a second
     * definition of the same figure, and across a selection it would be one
     * this class had to compute for itself.
     *
     * @param  array<string, mixed>  $input
     * @param  array<int, array<string, mixed>>  $sources
     * @return array<string, mixed>
     */
    private function transferParams(array $input, array $sources): array
    {
        return [
            // A capped source names its amount: "all of it" would be read by
            // BalanceTransfer as the whole balance, past the card's limit.
            'sources' => array_map(fn (array $s) => [
                'debt_id' => $s['debt']->id,
                'amount' => $s['capped'] ? $s['moved'] : $s['requested'],
            ], $sources),
            'name' => $input['name'] ?: 'Transferred balance',
            'fee_pct' => (float) $input['fee_pct'],
            'fee_min' => ($input['fee_min'] ?? null) === null ? null : (float) $input['fee_min'],
            'fee_max' => ($input['fee_max'] ?? null) === null ? null : (float) $input['fee_max'],
            'promo_months' => (int) $input['promo_months'],
            'promo_apr_pct' => (float) $input['promo_apr_pct'],
            'goto_apr_pct' => (float) $input['goto_apr_pct'],
            'deferred_interest' => (bool) ($input['deferred_interest'] ?? false),
        ];
    }

    /**
     * The plan actions this analysis is made of, so "save as a plan" stores
     * exactly what was projected rather than a second construction of it.
     *
     * @param  Collection<int, DebtAccount>  $selected
     * @param  array<string, mixed>  $input
     * @return array<int, array<string, mixed>>
     */
    public function actionsFor(Collection $selected, array $input, ?Carbon $today = null): array
    {
        $today ??= UserClock::today();
        $kind = OfferKind::from($input['offer_kind'] ?? OfferKind::BalanceTransfer->value);

        return $this->evaluate($selected, $input, $kind, $today)['courses'][1]['actions'];
    }

    /**
     * The offer's own asking payment: enough to clear the moved balance inside
     * the promotional window, or the loan's contractual payment — plus whatever
     * a partly-moved source still costs, since that has to be paid alongside.
     * A transfer shares the old payment out by balance (BalanceTransfer::split());
     * a loan is its own debt, so a source it only partly pays off keeps its
     * whole minimum.
     *
     * @param  array<string, mixed>  $input
     * @param  array<int, array<string, mixed>>  $sources
     */
    private function offerPayment(
        OfferKind $kind,
        array $input,
        array $sources,
        float $moved,
        float $fee,
    ): float {
        $remainder = 0.0;

        foreach ($sources as $source) {
            $left = $source['after_lump'] - $source['moved'];

            if ($left > 0.005) {
                $remainder += (float) $source['debt']->minimum_payment
                    * ($kind === OfferKind::ConsolidationLoan ? 1 : $left / $source['after_lump']);
            }
        }

        $payment = $kind === OfferKind::ConsolidationLoan
            ? $this->loanPayment($moved, $fee, $input)
            : $this->clearingPayment($moved + $fee, (float) $input['promo_apr_pct'], (int) $input['promo_months']);

        return round($payment + $remainder, 2);
    }

    /** @param  array<string, mixed>  $input */
    private function loanPayment(float $moved, float $fee, array $input): float
    {
        return $this->clearingPayment(
            $moved + $fee,
            (float) ($input['goto_apr_pct'] ?? 0),
            (int) ($input['term_months'] ?? 1),
        );
    }

    /**
     * Level payment that clears $principal over $months at $aprPct. The
     * ordinary annuity, with the 0% promo — much the commonest case — taken as
     * the straight division it is rather than through a formula that divides by
     * zero there.
     */
    public function clearingPayment(float $principal, float $aprPct, int $months): float
    {
        if ($months <= 0) {
            return $principal;
        }

        $rate = $aprPct / 1200;
        $payment = $rate <= 0
            ? $principal / $months
            : $principal * $rate / (1 - (1 + $rate) ** -$months);

        return ceil($payment * 100) / 100;
    }

    /**
     * The new card's credit limit, when the offer names one. A loan has no
     * such field: its amount is whatever it pays off.
     *
     * @param  array<string, mixed>  $input
     */
    private function creditLimit(array $input, OfferKind $kind): ?float
    {
        if ($kind !== OfferKind::BalanceTransfer || ($input['credit_limit'] ?? null) === null) {
            return null;
        }

        return round((float) $input['credit_limit'], 2);
    }

    /**
     * The most that can move onto a card with this limit once the fee is
     * posted on top, which is how issuers post it (BalanceTransfer adds the
     * fee to the new balance). Zero when even the minimum fee does not fit.
     *
     * The fee is a percentage clamped by an optional floor and cap, so the
     * answer is the limit over (1 + rate) unless a clamp binds, and then the
     * limit less that flat fee. Settled to the cent against feeOn() itself, so
     * its rounding decides the last cent rather than this arithmetic.
     *
     * @param  array<string, mixed>  $input
     */
    public function roomUnder(float $limit, array $input): float
    {
        $rate = (float) $input['fee_pct'] / 100;
        $room = $limit / (1 + $rate);

        if (($input['fee_min'] ?? null) !== null && $room * $rate < (float) $input['fee_min']) {
            $room = $limit - (float) $input['fee_min'];
        } elseif (($input['fee_max'] ?? null) !== null && $room * $rate > (float) $input['fee_max']) {
            $room = $limit - (float) $input['fee_max'];
        }

        $fits = fn (float $amount) => $amount + $this->feeOn($amount, $input) <= $limit + 0.000001;

        $room = floor(max(0.0, $room) * 100) / 100;
        for ($i = 0; $i < 3 && $room > 0 && ! $fits($room); $i++) {
            $room = round($room - 0.01, 2);
        }
        for ($i = 0; $i < 3 && $fits(round($room + 0.01, 2)); $i++) {
            $room = round($room + 0.01, 2);
        }

        return $room > 0 && $fits($room) ? $room : 0.0;
    }

    /**
     * Fit the moves under the card's room, in the order the sources already
     * stand: PlanContext::order(), so the dearest balance moves first and
     * what stays behind is the cheapest of them.
     *
     * @param  array<int, array<string, mixed>>  $sources
     * @return array<int, array<string, mixed>>
     */
    private function underLimit(array $sources, float $room): array
    {
        foreach ($sources as $i => $source) {
            $take = round(min($source['moved'], $room), 2);
            $room = round($room - $take, 2);

            if ($take < $source['moved'] - 0.005) {
                $sources[$i]['capped'] = true;
                $sources[$i]['left_behind'] = round($source['moved'] - $take, 2);
                $sources[$i]['moved'] = $take;
            }
        }

        return $sources;
    }

    /**
     * What the card's limit kept off it, per balance, for the sentence that
     * says so.
     *
     * @param  array<int, array<string, mixed>>  $sources
     * @return list<array{name: string, apr_pct: float, amount: float}>
     */
    private function leftBehind(array $sources): array
    {
        $rows = [];

        foreach ($sources as $source) {
            if ($source['capped']) {
                $rows[] = [
                    'name' => $source['debt']->name,
                    'apr_pct' => (float) $source['debt']->apr_pct,
                    'amount' => $source['left_behind'],
                ];
            }
        }

        return $rows;
    }

    /**
     * The offer's fee on what moves. Mirrors BalanceTransfer's own clamping
     * because a loan's origination fee is NewDebt's flat `fee` param and has
     * nowhere else to be computed — and because the floor and cap apply **once
     * to the aggregate**, which is the whole reason a transfer takes a list of
     * sources instead of being spelt as one action per card.
     *
     * @param  array<string, mixed>  $input
     */
    private function feeOn(float $moved, array $input): float
    {
        $fee = $moved * (float) $input['fee_pct'] / 100;

        if (($input['fee_min'] ?? null) !== null) {
            $fee = max($fee, (float) $input['fee_min']);
        }

        if (($input['fee_max'] ?? null) !== null) {
            $fee = min($fee, (float) $input['fee_max']);
        }

        return round($fee, 2);
    }

    /** @param  Collection<int, DebtAccount>  $debts */
    private function totalBalance(Collection $debts): float
    {
        return round((float) $debts->sum(fn (DebtAccount $d) => (float) $d->balance), 2);
    }

    /**
     * The balance-weighted rate across a selection, so total x rate reproduces
     * the debts' own combined monthly interest. Zero when there is no balance
     * to weight by, which feeInMonthsOfInterest() already answers null to.
     *
     * @param  Collection<int, DebtAccount>  $debts
     */
    private function weightedApr(Collection $debts): float
    {
        $balance = $this->totalBalance($debts);

        if ($balance <= 0) {
            return 0.0;
        }

        $weighted = (float) $debts->sum(fn (DebtAccount $d) => (float) $d->balance * (float) $d->apr_pct);

        return $weighted / $balance;
    }
}
