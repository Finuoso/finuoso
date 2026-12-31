<?php

namespace App\Http\Controllers;

use App\Enums\RuleMatchField;
use App\Models\Account;
use App\Models\Category;
use App\Models\CategoryAlias;
use App\Models\CategoryRule;
use App\Models\DismissedSuggestion;
use App\Models\ImportLayout;
use App\Models\RefusedBillSuggestion;
use App\Models\RefusedTransferPair;
use App\Support\CurrentUser;
use App\Support\Data\MerchantLexicon;
use App\Support\UserClock;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * The remembered "foreign import name → my category" list: repointing a
 * mapping that turned out wrong (a category got restructured), and the
 * escape hatch for forgetting one outright. Nothing is authored here: both
 * kinds are created as a side effect of committing an import — a file's own
 * category name from the rows, a merchant label from the preview's
 * unmapped-labels card.
 *
 * Both kinds live in one list, because they are one decision: "this foreign
 * name means that category of mine". They differ only in which door they came
 * in by, which is what the Source column says. A standing card enumerating the
 * seventeen merchant labels used to sit above this one; it was retired in
 * 2026-09 once a label could be mapped from the import preview, where it is
 * actually seen to matter. See the merchant-category rule in
 * docs/csv-import-rules.md.
 */
class CategoryAliasController extends Controller
{
    public function index(): View
    {
        $categories = Category::forUser()->ordered()->get();
        // Both sources, in one list. Filtering to File here is what the retired
        // merchant card made necessary; without it, a merchant mapping would be
        // invisible and so impossible to correct or forget.
        $aliases = CategoryAlias::forUser()->with('category')->orderBy('alias')->get();
        $rules = CategoryRule::forUser()->ordered()->with('category')->get();
        // Scoped through Account::visible() rather than a flag check, so a user
        // with Accounts off sees no card at all: their layouts survive untouched
        // and come back with the ledger, the same promise every other
        // account-reading site makes. See the accounts-off rule.
        $layouts = ImportLayout::forUser()
            ->whereIn('account_id', Account::visible()->select('id'))
            ->with('account')
            ->get()
            ->sortBy(fn (ImportLayout $layout) => [$layout->account?->name, $layout->id])
            ->values();
        $dismissals = DismissedSuggestion::forUser()->with('category')->orderBy('payee')->get();
        // Through Account::visible() for the layouts' reason.
        $refusedPairs = RefusedTransferPair::forUser()
            ->whereHas('in', fn ($q) => $q->whereIn('account_id', Account::visible()->select('id')))
            ->with(['out.account', 'in.account'])
            ->latest('id')->get();
        $refusedBills = RefusedBillSuggestion::forUser()
            ->where(fn ($either) => $either->whereNull('until')->orWhere('until', '>', UserClock::today()->toDateString()))
            ->orderBy('name')->get();
        $matchFields = RuleMatchField::cases();
        // The provenance of the merchant half of this list. It used to sit under
        // the standing merchant card; retiring that left no screen naming the
        // bundled table at all, and asOf() exists precisely so one does — a
        // table of five hundred merchants silently going stale is what it is
        // there to prevent.
        $merchantSource = MerchantLexicon::source();
        $merchantAsOf = MerchantLexicon::asOf();
        $merchantCount = MerchantLexicon::count();

        return view('settings.import-mappings', compact(
            'aliases', 'rules', 'layouts', 'dismissals', 'refusedPairs', 'refusedBills', 'categories', 'matchFields',
            'merchantSource', 'merchantAsOf', 'merchantCount',
        ));
    }

    public function update(Request $request, CategoryAlias $alias): RedirectResponse
    {
        abort_unless($alias->user_id === CurrentUser::id(), 404);

        $validated = $request->validate([
            'category_id' => ['required', Rule::exists('categories', 'id')->where('user_id', CurrentUser::id())],
        ]);

        $alias->update($validated);

        return redirect()->route('settings.import-mappings')
            ->with('status', 'Updated the category for "'.$alias->alias.'".');
    }

    public function destroy(CategoryAlias $alias): RedirectResponse
    {
        // Route-model binding is already user-scoped by BelongsToUser; assert it
        // anyway, the way every other controller here does.
        abort_unless($alias->user_id === CurrentUser::id(), 404);

        $alias->delete();

        return redirect()->route('settings.import-mappings')
            ->with('status', 'Forgot the import name "'.$alias->alias.'".');
    }
}
