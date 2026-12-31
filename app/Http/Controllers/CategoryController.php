<?php

namespace App\Http\Controllers;

use App\Enums\CashFlow;
use App\Http\Requests\StoreCategoryRequest;
use App\Http\Requests\UpdateCategoryRequest;
use App\Models\Bill;
use App\Models\BillLine;
use App\Models\Category;
use App\Models\CategoryAlias;
use App\Models\Transaction;
use App\Models\TransactionSplit;
use App\Support\CategoryDeletionImpact;
use App\Support\CurrentUser;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Enum;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

class CategoryController extends Controller
{
    public function index(): View
    {
        $categories = Category::forUser()
            ->ordered()
            ->get();

        $groups = $categories->pluck('group_name')->unique()->sort()->values();

        return view('categories.index', compact('categories', 'groups'));
    }

    public function store(StoreCategoryRequest $request): JsonResponse
    {
        $data = $request->validated();
        $data['sort_order'] = (int) (Category::forUser()
            ->where('cash_flow', $data['cash_flow'])
            ->where('group_name', $data['group_name'])
            ->max('sort_order') ?? -1) + 1;

        $category = Category::query()->create($data);

        // The row/header HTML is only used by the Budget Planner's Edit Categories
        // mode (to insert the new category without a page reload); the standalone
        // Categories page ignores these extra fields and reloads as it always has.
        return response()->json([
            'success' => true,
            'id' => $category->id,
            'cash_flow' => $category->cash_flow->value,
            'group_name' => $category->group_name,
            'category_row_html' => view('categories.partials._category-row', [
                'category' => $category, 'budget' => null,
            ])->render(),
            'group_header_html' => view('categories.partials._group-header', [
                'groupName' => $category->group_name, 'groupTotal' => 0,
            ])->render(),
        ], 201);
    }

    public function update(UpdateCategoryRequest $request, Category $category): JsonResponse
    {
        abort_unless($category->user_id === CurrentUser::id(), 404);

        $category->update($request->validated());

        return response()->json([
            'success' => true,
            'group_name' => $category->group_name,
            'group_header_html' => view('categories.partials._group-header', [
                'groupName' => $category->group_name, 'groupTotal' => 0,
            ])->render(),
        ]);
    }

    /**
     * What deleting this category would cost, fetched when the confirmation
     * modal opens. See App\Support\CategoryDeletionImpact for why it is counted
     * on demand rather than rendered onto the planner's rows.
     */
    public function deletionImpact(Category $category): JsonResponse
    {
        abort_unless($category->user_id === CurrentUser::id(), 404);

        return response()->json(CategoryDeletionImpact::make($category));
    }

    /**
     * Delete a category, optionally handing its ledger transactions to another.
     *
     * Budgets (with their items) and the whole tracking history go with it, by
     * cascade — that is the loss the confirmation modal spells out, and there is
     * no merge: summing a year's budget or a month's actuals into another
     * category would silently restate that category's history.
     */
    public function destroy(Request $request, Category $category): JsonResponse
    {
        // Before validation, so another user's category 404s rather than leaking
        // its existence through a 422 on the replacement rule.
        abort_unless($category->user_id === CurrentUser::id(), 404);

        $validated = $request->validate([
            // Rule::notIn, not `different:` — that compares two request fields,
            // and the category being deleted is a route parameter.
            'replacement_category_id' => [
                'nullable', 'integer',
                Rule::notIn([$category->id]),
                Rule::exists('categories', 'id')
                    ->where('user_id', CurrentUser::id())
                    ->where('cash_flow', $category->cash_flow->value),
            ],
        ], [
            'replacement_category_id.not_in' => 'A category cannot replace itself.',
            'replacement_category_id.exists' => 'Pick a replacement in the same section, or leave the transactions uncategorized.',
        ]);

        $replacementId = $validated['replacement_category_id'] ?? null;
        $reassigned = 0;

        // One transaction: steps 1-3 rehome data irreversibly, and none of it
        // should survive a delete that then fails.
        DB::transaction(function () use ($category, $replacementId, &$reassigned) {
            if ($replacementId !== null) {
                // Counted before either write, since each changes what matches.
                $reassigned = CategoryDeletionImpact::transactions($category)->count();

                Transaction::forUser()
                    ->where('category_id', $category->id)
                    ->update(['category_id' => $replacementId]);

                TransactionSplit::query()
                    ->whereHas('transaction', fn ($q) => $q->forUser())
                    ->where('category_id', $category->id)
                    ->update(['category_id' => $replacementId]);

                // A remembered import name means "this foreign name is that
                // category", so it should follow the category that took over.
                // No collision is possible: category_aliases is unique on
                // (user_id, alias_key), which one user's two categories can
                // never already share.
                CategoryAlias::forUser()
                    ->where('category_id', $category->id)
                    ->update(['category_id' => $replacementId]);

                Bill::forUser()
                    ->where('category_id', $category->id)
                    ->update(['category_id' => $replacementId]);

                BillLine::forUser()
                    ->where('category_id', $category->id)
                    ->update(['category_id' => $replacementId]);

                foreach (CategoryDeletionImpact::spotlights($category) as $widget) {
                    $widget->update(['settings' => ['category_id' => $replacementId] + $widget->settings]);
                }
            }

            // Without a replacement the schema already does the right thing:
            // transactions.category_id and transaction_splits.category_id are
            // nullOnDelete (the rows survive as Uncategorized), aliases cascade,
            // and a spotlight widget keeps its "this category no longer exists"
            // card.
            $category->delete();
        });

        return response()->json([
            'deleted' => true,
            'id' => $category->id,
            'cash_flow' => $category->cash_flow->value,
            'group_name' => $category->group_name,
            'reassigned_transactions' => $reassigned,
            'replacement_category_id' => $replacementId,
            // The planner reloads on zero — the empty state, the setup modal and
            // hasCategories are all server-rendered and would otherwise be stale.
            'categories_remaining' => Category::forUser()->count(),
        ]);
    }

    // Groups are a string column, not a table, so renaming one is a mass update of
    // every category in that group — scoped to one cash-flow section, since that is
    // the grain the planner's group header (and its drag-and-drop) works at.
    public function renameGroup(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'cash_flow' => ['required', new Enum(CashFlow::class)],
            'group_name' => ['required', 'string', 'max:40'],
            'new_name' => ['required', 'string', 'max:40'],
        ]);

        $cashFlow = (int) $validated['cash_flow'];
        $oldName = $validated['group_name'];
        // Already trimmed by the TrimStrings middleware (a blank name fails
        // `required` there); repeated here so a console/test caller can't slip
        // padding past it and create a group name that looks identical.
        $newName = trim($validated['new_name']);

        if ($newName === $oldName) {
            return response()->json(['success' => true, 'group_name' => $oldName]);
        }

        // Skipped for a case-only rename ("Food" → "food"): under MySQL's
        // case-insensitive collation this query would match the group against
        // itself and reject a legitimate rename (SQLite's binary = would not).
        if (strcasecmp($newName, $oldName) !== 0
            && Category::forUser()->where('cash_flow', $cashFlow)->where('group_name', $newName)->exists()) {
            throw ValidationException::withMessages([
                'new_name' => "This section already has a group named “{$newName}”.",
            ]);
        }

        // sort_order is positional *within* a group, so a rename leaves it alone.
        $renamed = Category::forUser()
            ->where('cash_flow', $cashFlow)
            ->where('group_name', $oldName)
            ->update(['group_name' => $newName]);

        if ($renamed === 0) {
            throw ValidationException::withMessages([
                'group_name' => 'That group no longer exists — reload the page.',
            ]);
        }

        return response()->json(['success' => true, 'group_name' => $newName]);
    }

    public function order(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'cash_flow' => ['required', new Enum(CashFlow::class)],
            'groups' => ['required', 'array', 'min:1'],
            'groups.*.group_name' => ['required', 'string', 'max:40'],
            'groups.*.category_ids' => ['required', 'array', 'min:1'],
            'groups.*.category_ids.*' => ['integer'],
        ]);

        $cashFlow = (int) $validated['cash_flow'];
        $ids = collect($validated['groups'])->flatMap(fn ($g) => $g['category_ids'])->all();
        $owned = Category::forUser()->where('cash_flow', $cashFlow)->pluck('id')->all();

        // The payload must account for every category in this cash-flow section
        // exactly once, or the client's view is stale. Scoping $owned to the
        // submitted cash_flow also rejects any id from a different section (even
        // the same user's) or another user's category outright.
        if (count($ids) !== count(array_unique($ids))
            || count($ids) !== count($owned)
            || array_diff($ids, $owned) !== []) {
            throw ValidationException::withMessages([
                'groups' => 'The category list is out of date — reload the page.',
            ]);
        }

        DB::transaction(function () use ($validated) {
            foreach ($validated['groups'] as $group) {
                foreach ($group['category_ids'] as $position => $id) {
                    Category::forUser()->whereKey($id)->update([
                        'group_name' => $group['group_name'],
                        'sort_order' => $position,
                    ]);
                }
            }
        });

        return response()->json(['success' => true]);
    }
}
