<?php

namespace App\Mcp\Prompts;

use App\Support\Money;
use Laravel\Mcp\Request;
use Laravel\Mcp\Server\Prompts\Argument;

/**
 * The debts as they stand, what the budget leaves for them and, given an
 * amount, what paying it would buy: the Overview's current course and its
 * "What would paying more buy me?" question, one figure at a time.
 */
class DebtCheckInPrompt extends GuidedPrompt
{
    public const SCOPES = ['read:debts'];

    protected string $name = 'debt_check_in';

    protected string $title = 'Debt check-in';

    protected string $description = <<<'MARKDOWN'
        Goes over the user's open debts in Finuoso: when the current course pays them off,
        the interest it costs and the order they clear in; what the budget leaves for debt
        each month; and, given a monthly amount, what paying it would change and which
        money would pay for it.
    MARKDOWN;

    /** @return list<Argument> */
    public function arguments(): array
    {
        return [
            new Argument('monthly_amount', 'A total monthly debt payment to weigh against the current one.'),
        ];
    }

    protected function steps(Request $request): string
    {
        $input = $request->validate([
            'monthly_amount' => ['sometimes', 'nullable', 'numeric', 'min:0', 'max:999999'],
        ]);
        $amount = isset($input['monthly_amount']) ? Money::plain((float) $input['monthly_amount']) : null;

        $steps = [
            'Call `debt_overview`. Tell me when my current course pays the debts off, the '
            .'interest it costs, the order they clear in, and what paying them in the other '
            .'order (avalanche or snowball) would change.',
            ($amount === null ? 'Call `payment_capacity`.' : "Call `payment_capacity` with monthly_amount {$amount}.")
            .' Tell me what my budget leaves for debt each month beyond the minimums. If it '
            .'cannot tell, say what is missing. Money drawn from savings is a balance going '
            .'down, so call it that, not affordable.',
        ];

        if ($amount !== null) {
            $steps[] = "Call `debt_payoff_at` with monthly_amount {$amount}. Compare it with the "
                .'current course: the debt-free date, the interest, and which money would pay for it.';
        }

        $steps[] = 'If I ask why the debts clear in that order, call `explain_figure` with key '
            .'`debt.payoff-order`.';

        return "Check in on my debts with me, using Finuoso.\n\n"
            .collect($steps)->map(fn (string $step, int $i) => ($i + 1).'. '.$step)->implode("\n");
    }
}
