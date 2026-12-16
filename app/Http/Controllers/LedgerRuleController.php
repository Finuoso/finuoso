<?php

namespace App\Http\Controllers;

use App\Enums\RuleMatchField;
use App\Models\Account;
use App\Models\CategoryRule;
use App\Services\LedgerRuleService;
use App\Support\CurrentUser;
use App\Support\LedgerSelection;
use App\Support\RulePattern;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * The two reads behind authoring a payee rule from the ledger (the
 * ledger-rule rule in docs/csv-import-rules.md). Neither writes: the rule is
 * saved with the act it rides on, the edit dialog's Save
 * (TransactionController::update()) or the bulk Categorize
 * (TransactionBulkController), so Cancel writes nothing, as the split editor
 * rule has it.
 */
class LedgerRuleController extends Controller
{
    /** Past this many different payees a selection is not one merchant, and no pattern is offered. */
    public const DERIVE_MAX_PAYEES = 200;

    public function __construct(private readonly LedgerRuleService $rules) {}

    /** What a pattern would claim in this ledger, read as the reader types. */
    public function reach(Request $request, Account $account): JsonResponse
    {
        abort_unless($account->user_id === CurrentUser::id(), 404);

        $validated = $request->validate([
            ...CategoryRule::validationRules(),
            'category_id' => ['nullable', Rule::exists('categories', 'id')->where('user_id', CurrentUser::id())],
            'rule_id' => ['nullable', 'integer'],
            'row' => ['nullable', 'integer'],
            'exclude' => ['sometimes', 'array', 'max:10000'],
            'exclude.*' => ['integer'],
        ]);

        $candidate = $this->candidate($validated['rule_id'] ?? null);
        $candidate->fill([
            'pattern' => $validated['pattern'],
            'match_field' => RuleMatchField::from($validated['match_field']),
            'category_id' => $validated['category_id'] ?? null,
        ]);

        return response()->json($this->rules->reach(
            $account,
            $candidate,
            array_map('intval', $validated['exclude'] ?? []),
            isset($validated['row']) ? (int) $validated['row'] : null,
        ));
    }

    /**
     * The one pattern every row of a selection shares, for the bulk Categorize
     * dialog's "From now on" tick. Null when there is none, and then the tick
     * is not offered; the same guarantee the suggestion review's tick keeps.
     */
    public function derive(Request $request, Account $account): JsonResponse
    {
        abort_unless($account->user_id === CurrentUser::id(), 404);
        $request->validate(LedgerSelection::rules());

        $payees = $account->transactions()
            ->whereIn('id', LedgerSelection::ids($request, $account))
            ->whereNull('transfer_id')
            ->whereDoesntHave('splits')
            ->distinct()
            ->limit(self::DERIVE_MAX_PAYEES + 1)
            ->pluck('payee')
            ->map(fn ($payee) => (string) $payee)
            ->all();

        $tooMany = count($payees) > self::DERIVE_MAX_PAYEES;

        return response()->json([
            'pattern' => $payees === [] || $tooMany ? null : RulePattern::shared($payees),
            'payees' => $tooMany ? null : count($payees),
        ]);
    }

    /** A fresh rule, or a copy of the user's own one being edited, so nothing is written here. */
    private function candidate(?int $ruleId): CategoryRule
    {
        if ($ruleId === null) {
            return new CategoryRule;
        }

        return clone CategoryRule::forUser()->findOrFail($ruleId);
    }
}
