<?php

namespace App\Http\Controllers;

use App\Enums\BulkAction;
use App\Enums\RuleMatchField;
use App\Models\Account;
use App\Models\CategoryRule;
use App\Services\LedgerRuleService;
use App\Services\TransactionBulkEditor;
use App\Support\CurrentUser;
use App\Support\LedgerSelection;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * The ledger's bulk edit: one action applied to many rows.
 *
 * Its own controller rather than a ninth method on TransactionController, which
 * is already eight actions of single-row work. The split is not size but kind:
 * every endpoint there takes a route-bound Transaction and this one takes a
 * *selection*, which is the only interesting thing about it. Which rows a
 * selection names is App\Support\LedgerSelection's.
 *
 * Validation is two passes because the payload depends on the action — there is
 * no rule set that is right for both "set this category" and "delete these" —
 * and BulkAction::rules() is where each action states its own.
 *
 * Categorize can also carry a payee rule, the dialog's "From now on" tick (the
 * ledger-rule rule in docs/csv-import-rules.md). It is written in the same
 * transaction as the batch, so a refused rule writes no category either.
 */
class TransactionBulkController extends Controller
{
    public function __construct(
        private readonly TransactionBulkEditor $editor,
        private readonly LedgerRuleService $rules,
    ) {}

    public function __invoke(Request $request, Account $account): JsonResponse
    {
        abort_unless($account->user_id === CurrentUser::id(), 404);

        $request->validate([
            'action' => ['required', Rule::enum(BulkAction::class)],
            ...LedgerSelection::rules(),
        ]);

        $action = BulkAction::from((string) $request->input('action'));
        $payload = $request->validate($action->rules());
        $rule = $action === BulkAction::SetCategory ? $this->validatedRule($request, $payload) : null;
        $ids = LedgerSelection::ids($request, $account);

        return DB::transaction(function () use ($account, $ids, $action, $payload, $rule) {
            $result = $this->editor->apply($account, $ids, $action, $payload)->toArray();

            if ($rule !== null) {
                $saved = $this->rules->save($account, $rule['attributes'], null, $rule['file_waiting'], $ids->all());
                $result['message'] .= ' · '.LedgerRuleService::sentence($saved);
            }

            return response()->json($result);
        });
    }

    /**
     * The optional rule beside a bulk Categorize. A rule must file into a
     * category, so it is refused beside "— Uncategorized —" rather than
     * dropped: the reader ticked it.
     *
     * @param  array<string, mixed>  $payload
     * @return ?array{attributes: array{pattern: string, match_field: RuleMatchField, category_id: int}, file_waiting: bool}
     */
    private function validatedRule(Request $request, array $payload): ?array
    {
        if (! $request->filled('rule')) {
            return null;
        }

        $rules = Arr::except(CategoryRule::validationRules(), 'category_id');
        $validated = $request->validate(
            [...Arr::prependKeysWith($rules, 'rule.'), 'rule.file_waiting' => ['sometimes', 'boolean']],
            [],
            ['rule.pattern' => 'pattern', 'rule.match_field' => 'match'],
        )['rule'];

        if (($payload['category_id'] ?? null) === null) {
            throw ValidationException::withMessages(['rule.pattern' => 'Choose a category for the rule to file into.']);
        }

        return [
            'attributes' => [
                'pattern' => $validated['pattern'],
                'match_field' => RuleMatchField::from($validated['match_field']),
                'category_id' => (int) $payload['category_id'],
            ],
            'file_waiting' => (bool) ($validated['file_waiting'] ?? false),
        ];
    }
}
