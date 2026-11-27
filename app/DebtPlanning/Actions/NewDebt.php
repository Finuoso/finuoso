<?php

namespace App\DebtPlanning\Actions;

use App\DebtPlanning\MinimumRule;
use App\DebtPlanning\PlanAction;
use App\DebtPlanning\PlanContext;
use App\Enactment\EnactmentAction;
use App\Enactment\EnactmentKind;
use App\Models\DebtAccount;
use Illuminate\Support\Collection;
use Illuminate\Support\Number;

/**
 * Borrow something new — a consolidation loan, a 0% purchase card.
 *
 * Pairs with LumpSum to model a consolidation properly: this adds the loan,
 * and one lump sum per debt it clears spends the proceeds. Splitting it that
 * way keeps each action a single idea and lets a partial consolidation (pay
 * off two of four cards) fall out with no extra params.
 */
class NewDebt extends PlanAction
{
    public function key(): string
    {
        return 'new_debt';
    }

    public function label(): string
    {
        return 'New borrowing';
    }

    public function description(): string
    {
        return 'Add a loan or card this plan takes on — pair it with lump sums to spend the proceeds.';
    }

    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:60'],
            'balance' => ['required', 'numeric', 'gt:0', 'max:99999999'],
            'apr_pct' => ['required', 'numeric', 'min:0', 'max:100'],
            'fee' => ['nullable', 'numeric', 'min:0', 'max:999999'],
            // Required here, unlike a transfer: new borrowing has no source
            // debt whose payment could stand in for an unanswered field.
        ] + ['minimum_payment' => ['required', 'numeric', 'gt:0', 'max:999999']] + MinimumRule::rules();
    }

    public function apply(Collection $debts, array $params, PlanContext $context): Collection
    {
        $fee = (float) ($params['fee'] ?? 0);
        $balance = round((float) $params['balance'] + $fee, 2);

        $debts->push((new DebtAccount)->forceFill([
            'id' => $this->nextDerivedId($debts),
            'name' => $params['name'],
            'balance' => $balance,
            'apr_pct' => (float) $params['apr_pct'],
            'promo_apr_pct' => null,
            'promo_ends_on' => null,
            'deferred_interest' => false,
            'minimum_payment' => MinimumRule::resolve($params, $balance),
            'balance_target' => null,
            'pay_by_date' => null,
        ]));

        return $debts;
    }

    public function fee(Collection $debts, array $params): float
    {
        return round((float) ($params['fee'] ?? 0), 2);
    }

    public function notices(Collection $debts, array $params, PlanContext $context): array
    {
        $balance = round((float) $params['balance'] + (float) ($params['fee'] ?? 0), 2);

        return array_values(array_filter([MinimumRule::notice($params, $balance)]));
    }

    public function summary(Collection $debts, array $params): string
    {
        return sprintf(
            'Borrow %s as %s at %s%%.',
            Number::currency((float) $params['balance']),
            $params['name'],
            rtrim(rtrim(number_format((float) $params['apr_pct'], 2), '0'), '.'),
        );
    }

    /**
     * A loan nobody has applied for yet.
     *
     * The largest gap of any action here: applying writes a funded loan onto
     * the debts, and a consolidation loan does not exist until a lender says
     * yes. The fee rides in the detail rather than the title because the title
     * should read as the thing to go and ask for, at the figure that was
     * borrowed rather than the figure that was owed a moment later.
     */
    public function enactment(Collection $debts, array $params, PlanContext $context): array
    {
        $fee = (float) ($params['fee'] ?? 0);

        return [new EnactmentAction(
            kind: EnactmentKind::OpenAccount,
            subject: (string) $params['name'],
            title: sprintf(
                'Take out %s — %s at %s%%.',
                $params['name'],
                Number::currency((float) $params['balance']),
                rtrim(rtrim(number_format((float) $params['apr_pct'], 2), '0'), '.'),
            ),
            detail: sprintf(
                'Finuoso has already added it to your debts%s, and is planning around the money '
                    .'being there. Nothing is borrowed until a lender agrees.',
                $fee > 0 ? sprintf(', with the %s fee on the balance', Number::currency($fee)) : '',
            ),
        )];
    }
}
