<?php

namespace App\Http\Controllers\Concerns;

use App\Models\DebtAccount;
use App\Models\SavingsGoal;
use App\Support\CloseoutRequest;
use App\Support\CurrentUser;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * The half of a close-out that is the same from either side.
 *
 * Both controllers take one goal, one debt, an amount and a timing answer; they
 * differ only in which of the two records the URL names and where they redirect
 * back to. Sharing the validation is what stops the two pages disagreeing about
 * what a legal close-out is — the reasoning the ledger's `_filter-fields`
 * partial records for its own two forms.
 *
 * Both ownership rules are `Rule::exists` scoped to the current user rather than
 * a lookup plus a 404, so a posted id belonging to somebody else fails as
 * validation rather than as a missing page: the record is not missing, it is
 * simply not theirs to name, and the modal can say so on the field.
 */
trait ClosesOutRecords
{
    /**
     * @param  'goal'|'debt'  $subject  which record the URL named
     * @return array<string, mixed>
     */
    private function closeoutRules(string $subject): array
    {
        $partner = $subject === 'goal'
            ? ['debt_id' => $this->ownedRule('debt_accounts')]
            : ['goal_id' => $this->ownedRule('savings_goals')];

        return $partner + [
            // Negative is meaningless and zero is legitimate — "I am just
            // closing this, the money is staying where it is" is a real answer,
            // and it is what the third radio posts.
            'amount' => ['required', 'numeric', 'min:0'],
            'already_paid' => ['nullable', 'boolean'],
            'leftover_to' => $this->ownedRule('savings_goals'),
            'note' => ['nullable', 'string', 'max:120'],
        ];
    }

    /**
     * A nullable id that must be an **open** record belonging to this user.
     *
     * The `closed_at` clause is the part worth stating: without it a reader
     * could close a goal against a debt they had already paid off last month,
     * which would write a second follow-up promising a payment that has no
     * balance behind it.
     */
    private function ownedRule(string $table): array
    {
        return ['nullable', 'integer', Rule::exists($table, 'id')
            ->where('user_id', CurrentUser::id())
            ->whereNull('closed_at')];
    }

    /**
     * Build the request the service acts on.
     *
     * The note is passed through as posted, or null. Defaulting it to the
     * debt's name is CloseoutService's job, not this one's — a request built
     * anywhere else should get the same default, and two places deciding what a
     * close-out is "spent on" is one more than can stay in step.
     */
    private function closeoutRequest(
        Request $request,
        ?SavingsGoal $goal,
        ?DebtAccount $debt,
    ): CloseoutRequest {
        $leftoverTo = $request->filled('leftover_to')
            ? SavingsGoal::forUser()->open()->find((int) $request->input('leftover_to'))
            : null;

        return new CloseoutRequest(
            goal: $goal,
            debt: $debt,
            amount: round((float) $request->input('amount', 0), 2),
            alreadyPaid: $request->boolean('already_paid'),
            // A goal closing alone has nowhere to send a leftover that is not
            // itself, and a debt-only close-out has no goal to have a leftover.
            leftoverTo: $goal === null ? null : $leftoverTo,
            note: $request->filled('note') ? (string) $request->input('note') : null,
        );
    }

    /** Resolve the partner id a close-out posted, or null. */
    private function partnerDebt(Request $request): ?DebtAccount
    {
        return $request->filled('debt_id')
            ? DebtAccount::forUser()->open()->find((int) $request->input('debt_id'))
            : null;
    }

    private function partnerGoal(Request $request): ?SavingsGoal
    {
        return $request->filled('goal_id')
            ? SavingsGoal::forUser()->open()->with('accounts')->find((int) $request->input('goal_id'))
            : null;
    }
}
