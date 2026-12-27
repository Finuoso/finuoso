<?php

namespace App\DebtPlanning\Actions;

use App\DebtPlanning\MinimumRule;
use App\DebtPlanning\PlanAction;
use App\DebtPlanning\PlanContext;
use App\Enactment\EnactmentAction;
use App\Enactment\EnactmentKind;
use App\Models\DebtAccount;
use App\Services\DebtPayoffCalculator;
use Illuminate\Support\Collection;
use Illuminate\Support\Number;

/**
 * Move one or more balances onto a new card, usually at a promotional rate,
 * for a fee. The promo is optional: without one the card simply charges
 * `goto_apr_pct` from the start.
 *
 * The action the whole feature exists for. Three of its params carry the
 * answer and two of them are the ones offers do not advertise:
 *
 * - `goto_apr_pct` is what the new card charges once the promo ends, and it
 *   swings the verdict further than the fee does. A transfer that saves a few
 *   hundred against a 10% go-to rate loses well over a thousand against 25%.
 * - `deferred_interest` marks the promo as the kind that only *defers*
 *   interest. Nothing else about the offer changes, and the cost of missing
 *   the deadline is the entire promo period's interest at the go-to rate.
 *
 * The fee is added to the transferred balance, which is how issuers actually
 * post it, and is reported through fee() as well so total cost can name it
 * separately from interest.
 *
 * **One card, several sources.** `sources` is a list because that is how the
 * product is actually used: a single 0% offer clears three cards. Modeling it
 * as three separate transfers pushed three hypothetical cards, charged the
 * fee's floor and cap three times, and committed three copies of the same
 * monthly payment — so a plan's committed total came out treble what the user
 * would owe. The old scalar `from_debt_id`/`amount` pair is still read, since
 * stored rows and the offer analyzer's transient plans (App\Services\OfferAnalyzer)
 * both write it.
 */
class BalanceTransfer extends PlanAction
{
    public function __construct(private DebtPayoffCalculator $calculator) {}

    public function key(): string
    {
        return 'balance_transfer';
    }

    public function label(): string
    {
        return 'Balance transfer';
    }

    public function description(): string
    {
        return 'Move one or more balances to another card, often at a promotional rate, paying a one-time fee.';
    }

    public function rules(): array
    {
        return [
            // The scalar pair stays valid input, not merely readable state:
            // the analyzer posts it, and a one-source transfer typed by hand
            // should not have to be spelt as a list.
            'from_debt_id' => ['required_without:params.sources', 'nullable', 'integer'],
            'amount' => ['nullable', 'numeric', 'min:0', 'max:99999999'],
            'sources' => ['sometimes', 'array', 'min:1', 'max:12'],
            'sources.*.debt_id' => ['required', 'integer'],
            'sources.*.amount' => ['nullable', 'numeric', 'min:0', 'max:99999999'],
            'name' => ['nullable', 'string', 'max:60'],
            'fee_pct' => ['required', 'numeric', 'min:0', 'max:100'],
            'fee_min' => ['nullable', 'numeric', 'min:0', 'max:999999'],
            'fee_max' => ['nullable', 'numeric', 'min:0', 'max:999999'],
            // The promo is optional — plenty of transfers are a plain move to
            // a cheaper card — but it is both halves or neither. The action
            // modal opts into it the way the Edit Debt modal does; the offer
            // analyzer always posts one.
            'promo_months' => ['nullable', 'required_with:params.promo_apr_pct', 'integer', 'min:1', 'max:60'],
            'promo_apr_pct' => ['nullable', 'required_with:params.promo_months', 'numeric', 'min:0', 'max:100'],
            'goto_apr_pct' => ['required', 'numeric', 'min:0', 'max:100'],
            'deferred_interest' => ['nullable', 'boolean'],
        ] + MinimumRule::rules();
    }

    public function messages(): array
    {
        return [
            'from_debt_id.required_without' => 'Tick at least one balance to move.',
            'sources.min' => 'Tick at least one balance to move.',
        ];
    }

    public function apply(Collection $debts, array $params, PlanContext $context): Collection
    {
        $moves = $this->moves($debts, $params);
        $moved = array_sum(array_column($moves, 'amount'));

        if ($moved <= 0) {
            return $debts;
        }

        $fee = $this->feeOn($moved, $params);
        $promo = $this->hasPromo($params);
        $balance = round($moved + $fee, 2);

        // A payment or a minimum named for the new card is the reader's own
        // answer, so the old card keeps the one it had. Only the blank field
        // is worked out here, and only then is the old card's payment shared.
        //
        // Read first, then move: a full move leaves a source at zero, and a
        // pay-by requirement solved on that is zero too.
        $split = MinimumRule::fallsBack($params, $balance) ? $this->split($moves, $context) : [];

        foreach ($moves as $i => $move) {
            $move['debt']->balance = round((float) $move['debt']->balance - $move['amount'], 2);

            if (($split[$i]['minimum'] ?? null) !== null) {
                $move['debt']->minimum_payment = $split[$i]['minimum'];
            }
        }

        $debts->push((new DebtAccount)->forceFill([
            'id' => $this->nextDerivedId($debts),
            'name' => ($params['name'] ?? '') ?: 'Transferred balance',
            'balance' => $balance,
            'apr_pct' => (float) $params['goto_apr_pct'],
            'promo_apr_pct' => $promo ? (float) $params['promo_apr_pct'] : null,
            // The inverse of promoMonths(), which counts a month as covered
            // while its charge date — today + m months — falls on or before the
            // end date. So N months of promo is an end date N months out.
            'promo_ends_on' => $promo ? $context->today->copy()->addMonths((int) $params['promo_months']) : null,
            // Deferral describes a promo; with none there is nothing to defer.
            'deferred_interest' => $promo && (bool) ($params['deferred_interest'] ?? false),
            'minimum_payment' => MinimumRule::resolve(
                $params,
                $balance,
                fallback: round(array_sum(array_column($split, 'goes')), 2),
            ),
            'balance_target' => null,
            'pay_by_date' => null,
        ]));

        return $debts;
    }

    public function fee(Collection $debts, array $params): float
    {
        $moved = array_sum(array_column($this->moves($debts, $params), 'amount'));

        return $moved > 0 ? $this->feeOn($moved, $params) : 0.0;
    }

    public function summary(Collection $debts, array $params): string
    {
        $moves = $this->moves($debts, $params);

        if ($moves === []) {
            return 'Transfer from a debt that no longer exists — this action does nothing.';
        }

        $moved = array_sum(array_column($moves, 'amount'));
        $names = array_map(fn (array $m) => $m['debt']->name, $moves);

        return sprintf(
            'Move %s from %s at %s. Fee %s.',
            Number::currency($moved),
            $this->join($names),
            $this->terms($params),
            Number::currency($this->feeOn($moved, $params)),
        );
    }

    /**
     * Opening the card, then one move per source.
     *
     * Two items rather than one because they are two errands with two
     * counterparties and, usually, two different days — and because a transfer
     * that half-completes is the ordinary case, not an edge one. The moves are
     * per *source* for the same reason `sources` is a list at all: one offer
     * clearing three cards is three separate things to ask for.
     *
     * Each move names the balance Finuoso is now showing against the one still
     * owed, which is the honest version of what applying just did — the stored
     * row moved, the card did not.
     */
    public function enactment(Collection $debts, array $params, PlanContext $context): array
    {
        $moves = $this->moves($debts, $params);

        if ($moves === []) {
            return [];
        }

        $card = ($params['name'] ?? '') ?: 'Transferred balance';
        $moved = array_sum(array_column($moves, 'amount'));
        $fee = $this->feeOn($moved, $params);

        $items = [new EnactmentAction(
            kind: EnactmentKind::OpenAccount,
            subject: $card,
            title: sprintf(
                'Open %s — %s at %s.',
                $card,
                Number::currency(round($moved + $fee, 2)),
                $this->terms($params),
            ),
            detail: sprintf(
                'Finuoso has already added this card to your debts%s. Every figure below is '
                    .'running on an account you do not have yet.',
                $fee > 0 ? sprintf(', with the %s fee on the balance', Number::currency($fee)) : '',
            ),
        )];

        foreach ($moves as $move) {
            $debt = $move['debt'];
            $items[] = new EnactmentAction(
                kind: EnactmentKind::MoveBalance,
                subject: $debt->name,
                title: sprintf('Move %s from %s onto %s.', Number::currency($move['amount']), $debt->name, $card),
                detail: sprintf(
                    'Finuoso now shows %s at %s. It is still %s until the transfer goes through.',
                    $debt->name,
                    Number::currency(round((float) $debt->balance - $move['amount'], 2)),
                    Number::currency((float) $debt->balance),
                ),
            );
        }

        return $items;
    }

    public function notices(Collection $debts, array $params, PlanContext $context): array
    {
        $notices = [];

        foreach ($this->requested($params) as $source) {
            $debt = $debts->firstWhere('id', (int) ($source['debt_id'] ?? 0));

            if ($debt === null) {
                $notices[] = 'One source debt no longer exists — nothing moves from it.';

                continue;
            }

            $available = $this->available($debt);
            $wanted = $source['amount'] === null ? $available : (float) $source['amount'];

            if ($available <= 0) {
                $notices[] = sprintf('%s is already cleared by this point in the plan — nothing moves from it.', $debt->name);
            } elseif ($wanted > $available) {
                $notices[] = sprintf(
                    'Only %s of the %s asked for moves from %s; that is all it owes here.',
                    Number::currency($available),
                    Number::currency($wanted),
                    $debt->name,
                );
            }
        }

        $moved = array_sum(array_column($this->moves($debts, $params), 'amount'));

        if ($moved > 0) {
            $balance = round($moved + $this->feeOn($moved, $params), 2);
            $notices = array_values(array_filter([
                ...$notices,
                MinimumRule::notice($params, $balance),
                ...(MinimumRule::fallsBack($params, $balance) ? $this->splitNotices($debts, $params, $context) : []),
            ]));
        }

        return $notices;
    }

    /**
     * What was asked for, in one shape. A missing `sources` list falls back to
     * the scalar pair; a `sources` list wins outright when both are present.
     *
     * @return list<array{debt_id: int, amount: float|null}>
     */
    private function requested(array $params): array
    {
        $sources = $params['sources'] ?? null;

        if (! is_array($sources) || $sources === []) {
            return isset($params['from_debt_id'])
                ? [[
                    'debt_id' => (int) $params['from_debt_id'],
                    'amount' => ($params['amount'] ?? null) === null ? null : (float) $params['amount'],
                ]]
                : [];
        }

        return array_values(array_map(fn (array $s) => [
            'debt_id' => (int) ($s['debt_id'] ?? 0),
            'amount' => ($s['amount'] ?? null) === null ? null : (float) $s['amount'],
        ], array_filter($sources, 'is_array')));
    }

    /**
     * What actually moves, per source, against the debts as they stand now.
     * Sources that resolve to nothing are dropped rather than carried as zeros
     * — every caller wants the moves, and notices() reports the rest.
     *
     * @param  Collection<int, DebtAccount>  $debts
     * @return list<array{debt: DebtAccount, amount: float}>
     */
    private function moves(Collection $debts, array $params): array
    {
        $moves = [];

        foreach ($this->requested($params) as $source) {
            $debt = $debts->firstWhere('id', $source['debt_id']);

            if ($debt === null) {
                continue;
            }

            $available = $this->available($debt);
            $amount = $source['amount'] === null
                ? $available
                : max(0.0, min($source['amount'], $available));

            if ($amount > 0) {
                $moves[] = ['debt' => $debt, 'amount' => round($amount, 2)];
            }
        }

        return $moves;
    }

    /**
     * Balance above the debt's own endpoint. LumpSum has always respected
     * balance_target and this did not, so the same $500-floor debt could be
     * transferred to zero but not paid to zero.
     */
    private function available(DebtAccount $debt): float
    {
        return max(0.0, (float) $debt->balance - (float) ($debt->balance_target ?? 0));
    }

    /**
     * What each source costs a month today, and how a partial move divides it:
     * `goes` to the new card, `stays` on the old one, which between them are
     * exactly today's payment.
     *
     * The cost is asked of the payoff engine rather than read off
     * `minimum_payment`: a source on a pay-by deadline costs the payment that
     * deadline needs, and summing bare minimums quietly proposed paying the new
     * card less than the old debts were costing.
     *
     * **A partial move shares the payment by the share of the balance moved.**
     * It used to hand the new card the whole of it while the old card kept its
     * own, so moving part of a $255/mo balance added $255 a month to the plan.
     * What stays is asked of the engine again, on the balance that is left, so
     * a deadline is still met; the rest goes. `minimum` is the old card's new
     * minimum, null when it keeps its own: a full move, or one that leaves the
     * debt at its balance target, where the simulation has nothing left to pay.
     *
     * Reads the debts and moves nothing.
     *
     * @param  list<array{debt: DebtAccount, amount: float}>  $moves
     * @return list<array{goes: float, stays: float, minimum: float|null}>
     */
    private function split(array $moves, PlanContext $context): array
    {
        return array_map(function (array $move) use ($context) {
            $debt = $move['debt'];
            $cost = $this->calculator->committedPayment($debt, $context->today);
            $balance = (float) $debt->balance;
            $left = round($balance - $move['amount'], 2);

            if ($left <= (float) ($debt->balance_target ?? 0) + 0.005) {
                return ['goes' => $cost, 'stays' => 0.0, 'minimum' => null];
            }

            $after = clone $debt;
            $after->balance = $left;
            $after->minimum_payment = round(min((float) $debt->minimum_payment, $balance) * $left / $balance, 2);

            $stays = min($cost, $this->calculator->committedPayment($after, $context->today));

            return [
                'goes' => round($cost - $stays, 2),
                'stays' => $stays,
                'minimum' => (float) $after->minimum_payment,
            ];
        }, $moves);
    }

    /**
     * The split, said on the plan card: applying the plan writes the old
     * card's smaller minimum, and it is an estimate only its issuer can settle.
     *
     * @param  Collection<int, DebtAccount>  $debts
     * @return list<string>
     */
    private function splitNotices(Collection $debts, array $params, PlanContext $context): array
    {
        $moves = $this->moves($debts, $params);
        $notices = [];

        foreach ($this->split($moves, $context) as $i => $share) {
            if ($share['minimum'] !== null) {
                $notices[] = sprintf(
                    '%s keeps %s of its %s a month and the new card takes %s, by the share of the balance that moves.',
                    $moves[$i]['debt']->name,
                    Number::currency($share['stays']),
                    Number::currency($share['stays'] + $share['goes']),
                    Number::currency($share['goes']),
                );
            }
        }

        return $notices;
    }

    /** Percentage of the moved total, with the offer's floor and cap applied. */
    private function feeOn(float $moved, array $params): float
    {
        $fee = $moved * (float) $params['fee_pct'] / 100;

        if (($params['fee_min'] ?? null) !== null) {
            $fee = max($fee, (float) $params['fee_min']);
        }

        if (($params['fee_max'] ?? null) !== null) {
            $fee = min($fee, (float) $params['fee_max']);
        }

        return round($fee, 2);
    }

    /** Both halves present — rules() refuses one without the other. */
    private function hasPromo(array $params): bool
    {
        return ($params['promo_apr_pct'] ?? null) !== null && (int) ($params['promo_months'] ?? 0) >= 1;
    }

    /** "0% for 12 months, then 24%", or just "24%" without a promo. */
    private function terms(array $params): string
    {
        if (! $this->hasPromo($params)) {
            return $this->pct($params['goto_apr_pct']).'%';
        }

        return sprintf(
            '%s%% for %d months, then %s%%',
            $this->pct($params['promo_apr_pct']),
            (int) $params['promo_months'],
            $this->pct($params['goto_apr_pct']),
        );
    }

    private function pct(mixed $value): string
    {
        return rtrim(rtrim(number_format((float) $value, 2), '0'), '.');
    }

    /** @param  list<string>  $names */
    private function join(array $names): string
    {
        return count($names) === 1 ? $names[0] : implode(', ', array_slice($names, 0, -1)).' and '.end($names);
    }
}
