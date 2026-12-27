<?php

namespace App\Http\Controllers;

use App\DebtPlanning\ActionRegistry;
use App\Http\Controllers\Concerns\BuildsDebtContext;
use App\Models\DebtPlan;
use App\Models\DebtPlanAction;
use App\Support\CurrentUser;
use App\Support\NumericInput;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * The moves inside a plan. Every action type validates itself: the controller
 * asks the registry for the handler named by `type` and applies its rules() to
 * the posted `params`, so adding an action kind needs nothing here.
 */
class DebtPlanActionController extends Controller
{
    use BuildsDebtContext;

    /** Money and rate fields any action might post, sanitized before validation. */
    private const NUMERIC_PARAMS = [
        'amount', 'fee_pct', 'fee_min', 'fee_max', 'promo_apr_pct',
        'goto_apr_pct', 'minimum_payment', 'minimum_fixed', 'minimum_pct',
        'minimum_floor', 'balance', 'apr_pct', 'fee',
    ];

    /**
     * The note, as the modal's field allows it (maxlength 255). It was written
     * unvalidated: the column is `text`, so one account could store megabytes a
     * row, and an array posted as `note` was a 500.
     */
    private function validatedNote(Request $request): ?string
    {
        return $request->validate(['note' => ['nullable', 'string', 'max:255']])['note'] ?? null;
    }

    /** The list-shaped params, whose rows each carry a money field of their own. */
    private const NUMERIC_LISTS = ['sources', 'targets'];

    public function store(Request $request, DebtPlan $plan, ActionRegistry $registry): RedirectResponse
    {
        $this->ownedPlan($plan);

        $type = $request->validate([
            'type' => ['required', 'string', Rule::in($registry->keys())],
        ])['type'];

        $params = $this->validatedParams($request, $registry, $type);

        DebtPlanAction::create([
            'plan_id' => $plan->id,
            'type' => $type,
            'sort_order' => (int) $plan->actions()->max('sort_order') + 1,
            'params' => $params,
            'note' => $this->validatedNote($request),
        ]);

        return redirect()->back()->with('status', 'Action added.');
    }

    public function update(Request $request, DebtPlanAction $action, ActionRegistry $registry): RedirectResponse
    {
        $this->ownedAction($action);

        $action->update([
            'params' => $this->validatedParams($request, $registry, $action->type),
            'note' => $this->validatedNote($request),
        ]);

        return redirect()->back()->with('status', 'Action updated.');
    }

    public function destroy(DebtPlanAction $action): RedirectResponse
    {
        $this->ownedAction($action);
        $action->delete();

        return redirect()->back()->with('status', 'Action removed.');
    }

    /**
     * Run the handler's own rules over the posted params. Keys are validated
     * under a `params.` prefix so the error bag matches the field names, then
     * the prefix is stripped for storage.
     */
    private function validatedParams(Request $request, ActionRegistry $registry, string $type): array
    {
        $params = NumericInput::sanitizeFields(
            (array) $request->input('params', []),
            self::NUMERIC_PARAMS,
        );

        // A multi-debt action posts one row per debt, so the money fields are a
        // level down. Rows arrive keyed by their markup index and are
        // deliberately *not* re-indexed: the actions read them with array_filter
        // and every rule is a `*` wildcard, so a gap costs nothing and
        // renumbering would only invite the two sides to disagree.
        foreach (self::NUMERIC_LISTS as $list) {
            if (! is_array($params[$list] ?? null)) {
                continue;
            }

            foreach ($params[$list] as $key => $row) {
                if (is_array($row)) {
                    $params[$list][$key] = NumericInput::sanitizeFields($row, ['amount', 'stay_payment']);
                }
            }
        }

        $request->merge(['params' => $params]);

        $handler = $registry->get($type);

        $rules = [];
        foreach ($handler->rules() as $key => $rule) {
            $rules["params.{$key}"] = $rule;
        }

        $messages = [];
        foreach ($handler->messages() as $key => $message) {
            $messages["params.{$key}"] = $message;
        }

        return $request->validate($rules, $messages)['params'] ?? [];
    }

    private function ownedAction(DebtPlanAction $action): void
    {
        abort_if($action->user_id !== CurrentUser::id(), 404);
    }
}
