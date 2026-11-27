<?php

namespace App\Retirement\Milestones;

use App\Retirement\Milestone;
use App\Retirement\MilestoneContext;
use App\Retirement\ProjectionState;
use Illuminate\Support\Collection;
use Illuminate\Support\Number;

/**
 * A single sum in or out on one date — an inheritance, a house sale, a new
 * roof, a wedding, a car.
 *
 * The amount is signed: positive arrives, negative leaves. One field rather
 * than a direction picker beside a magnitude, because the two spellings then
 * disagree about what a negative number in the "amount" box means.
 *
 * It is entered in **today's dollars**, the same reading the retirement spend
 * figure takes, and `inflate` says whether it should keep pace with prices
 * between now and then. Both answers are right for different things: a house
 * sale twenty years out is worth arguing about in future dollars, while a
 * fixed-sum bequest named in a will is not.
 *
 * Before retirement an unnamed destination is split across the accounts by the
 * same weights new contributions already follow — the shape the reader has
 * chosen, rather than a second opinion about it. After retirement it lands on
 * the pot, which is the only balance there is.
 */
class OneOff extends Milestone
{
    public function key(): string
    {
        return 'one_off';
    }

    public function label(): string
    {
        return 'One-off amount';
    }

    public function description(): string
    {
        return 'A single sum arriving or leaving on one date — an inheritance, a house sale, a big repair. Enter a negative amount for money going out.';
    }

    public function rules(): array
    {
        return [
            'amount' => ['required', 'numeric', 'min:-99999999', 'max:99999999', 'not_in:0'],
            'account_id' => ['nullable', 'integer'],
            'inflate' => ['nullable', 'boolean'],
        ];
    }

    public function messages(): array
    {
        return [
            'amount.not_in' => 'Enter an amount — positive for money arriving, negative for money going out.',
            'amount.required' => 'Enter an amount — positive for money arriving, negative for money going out.',
        ];
    }

    public function apply(ProjectionState $state, array $params, MilestoneContext $context): void
    {
        $amount = (float) $params['amount'];

        if (($params['inflate'] ?? false)) {
            $amount *= $context->inflator();
        }

        $id = ($params['account_id'] ?? null) === null || $params['account_id'] === ''
            ? null
            : (int) $params['account_id'];

        if ($id === null || $state->retired) {
            $state->credit($amount);

            return;
        }

        $index = $state->indexOf($id);

        // A named account that has since been deleted takes nothing, rather
        // than quietly spreading the money over the others — the same
        // distinction the debt lump sum draws between degrading and surprising.
        if ($index === null) {
            return;
        }

        $state->credit($amount, $index);
    }

    public function summary(Collection $accounts, array $params): string
    {
        $amount = (float) ($params['amount'] ?? 0);
        $name = $this->accountName($accounts, $params['account_id'] ?? null);

        $money = Number::currency(abs($amount));
        $inflated = ($params['inflate'] ?? false) ? ' in today’s money, keeping pace with prices' : '';

        if (($params['account_id'] ?? null) !== null && $name === null) {
            return 'Move money to or from an account that no longer exists — this milestone does nothing.';
        }

        $where = $name === null ? '' : ($amount >= 0 ? ' into '.$name : ' from '.$name);

        return $amount >= 0
            ? sprintf('Add %s%s%s.', $money, $where, $inflated)
            : sprintf('Take out %s%s%s.', $money, $where, $inflated);
    }

    public function notices(Collection $accounts, array $params, MilestoneContext $context): array
    {
        $notices = [];

        if (($params['account_id'] ?? null) !== null
            && $this->accountName($accounts, $params['account_id']) === null) {
            $notices[] = 'The account this names no longer exists, so nothing moves.';
        } elseif (($params['account_id'] ?? null) !== null && $context->isDrawdown()) {
            $notices[] = 'After you retire the accounts are one pot, so this lands on the pot rather than on that account.';
        }

        return $notices;
    }
}
