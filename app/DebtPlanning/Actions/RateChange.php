<?php

namespace App\DebtPlanning\Actions;

use App\DebtPlanning\PlanAction;
use App\DebtPlanning\PlanContext;
use App\Enactment\EnactmentAction;
use App\Enactment\EnactmentKind;
use Illuminate\Support\Collection;

/**
 * Refinance: the same balance at a different rate, optionally with a fee and a
 * different minimum payment. A rate you have been offered but not yet taken.
 */
class RateChange extends PlanAction
{
    public function key(): string
    {
        return 'rate_change';
    }

    public function label(): string
    {
        return 'Rate change';
    }

    public function description(): string
    {
        return 'Refinance one debt to a different rate, keeping the balance.';
    }

    public function rules(): array
    {
        return [
            'debt_id' => ['required', 'integer'],
            'apr_pct' => ['required', 'numeric', 'min:0', 'max:100'],
            'minimum_payment' => ['nullable', 'numeric', 'gt:0', 'max:999999'],
            'fee' => ['nullable', 'numeric', 'min:0', 'max:999999'],
        ];
    }

    public function apply(Collection $debts, array $params, PlanContext $context): Collection
    {
        $debt = $debts->firstWhere('id', (int) ($params['debt_id'] ?? 0));

        if ($debt === null) {
            return $debts;
        }

        $debt->apr_pct = (float) $params['apr_pct'];

        // A refinance replaces the old terms outright, promo included
        $debt->promo_apr_pct = null;
        $debt->promo_ends_on = null;
        $debt->deferred_interest = false;

        if (($params['minimum_payment'] ?? null) !== null) {
            $debt->minimum_payment = (float) $params['minimum_payment'];
        }

        if (($params['fee'] ?? null) !== null) {
            $debt->balance = round((float) $debt->balance + (float) $params['fee'], 2);
        }

        return $debts;
    }

    public function fee(Collection $debts, array $params): float
    {
        return round((float) ($params['fee'] ?? 0), 2);
    }

    public function summary(Collection $debts, array $params): string
    {
        $debt = $debts->firstWhere('id', (int) ($params['debt_id'] ?? 0));

        if ($debt === null) {
            return 'Rate change on a debt that no longer exists — this action does nothing.';
        }

        return sprintf(
            'Refinance %s to %s%%.',
            $debt->name,
            rtrim(rtrim(number_format((float) $params['apr_pct'], 2), '0'), '.'),
        );
    }

    /**
     * The purest case in the feature, and the one it was built for.
     *
     * This action's whole premise — see the class docblock — is "a rate you
     * have been offered but not yet taken", so applying a plan containing one
     * writes a rate onto a debt that the issuer is still charging the old one
     * on. The detail names the old rate against the new deliberately: the
     * reader needs to see what the app is now assuming, not merely be told to
     * go and ask.
     *
     * It never claims the reader *holds* the offer. The app cannot tell an
     * offer already in hand from a rate typed hopefully, so the title asks and
     * the detail says what is riding on the answer.
     */
    public function enactment(Collection $debts, array $params, PlanContext $context): array
    {
        $debt = $debts->firstWhere('id', (int) ($params['debt_id'] ?? 0));

        if ($debt === null) {
            return [];
        }

        $to = $this->pct($params['apr_pct']);

        return [new EnactmentAction(
            kind: EnactmentKind::RequestRate,
            subject: $debt->name,
            title: sprintf('Get %s onto %s%%.', $debt->name, $to),
            detail: sprintf(
                'Finuoso is projecting %s at %s%% from today, down from %s%%. Until the '
                    .'issuer agrees, every figure that uses it is optimistic.',
                $debt->name,
                $to,
                $this->pct($debt->apr_pct),
            ),
            dueOn: $debt->pay_by_date,
        )];
    }

    private function pct(mixed $value): string
    {
        return rtrim(rtrim(number_format((float) $value, 2), '0'), '.');
    }
}
