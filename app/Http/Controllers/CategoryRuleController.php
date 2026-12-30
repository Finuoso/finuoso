<?php

namespace App\Http\Controllers;

use App\Enums\RuleMatchField;
use App\Models\CategoryRule;
use App\Support\CurrentUser;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * CRUD for the user's payee/memo categorization rules — see the settings page
 * at App\Http\Controllers\CategoryAliasController@index, which renders both
 * the remembered import aliases and these rules on one page. Unlike an alias,
 * a rule's pattern is authored and edited by the user directly rather than
 * being a byproduct of committing an import.
 */
class CategoryRuleController extends Controller
{
    use Concerns\SavesListOrder;

    public function store(Request $request): RedirectResponse
    {
        $validated = $this->validated($request);

        CategoryRule::createAppended($validated);

        return redirect()->route('settings.import-mappings')
            ->with('status', 'Added a rule for "'.$validated['pattern'].'".');
    }

    public function update(Request $request, CategoryRule $rule): RedirectResponse
    {
        abort_unless($rule->user_id === CurrentUser::id(), 404);

        $rule->update($this->validated($request));

        return redirect()->route('settings.import-mappings')
            ->with('status', 'Updated the rule for "'.$rule->pattern.'".');
    }

    public function destroy(CategoryRule $rule): RedirectResponse
    {
        abort_unless($rule->user_id === CurrentUser::id(), 404);

        $rule->delete();

        return redirect()->route('settings.import-mappings')
            ->with('status', 'Removed the rule for "'.$rule->pattern.'".');
    }

    /**
     * Reorders the user's full rule set — the array's position becomes each
     * rule's sort_order, which is also its match precedence.
     */
    public function order(Request $request): JsonResponse
    {
        return $this->saveListOrder($request, CategoryRule::forUser(),
            'The rule list is out of date — reload the page.');
    }

    /**
     * @return array{pattern: string, match_field: RuleMatchField, category_id: int}
     */
    private function validated(Request $request): array
    {
        $validated = $request->validate(CategoryRule::validationRules());

        $validated['match_field'] = RuleMatchField::from($validated['match_field']);

        return $validated;
    }
}
