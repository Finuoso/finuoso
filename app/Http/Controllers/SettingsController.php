<?php

namespace App\Http\Controllers;

use App\Enums\CashFlowTerms;
use App\Enums\CategorySort;
use App\Enums\ColorMode;
use App\Enums\Density;
use App\Models\UserSetting;
use App\Services\AccountLinkReleaser;
use App\Services\LedgerDataPurger;
use App\Support\CurrentUser;
use App\Support\UserClock;
use App\Support\ViewPreference;
use Illuminate\Contracts\View\View;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class SettingsController extends Controller
{
    /**
     * `/` is the single post-authentication destination — fortify.home, the
     * Socialite callback, invite acceptance and the passkey login script all point
     * here rather than at a fixed page, so the landing-page preference is honoured
     * however the user signed in.
     */
    public function home(Request $request): RedirectResponse
    {
        return redirect()->route($request->user()->settings->landingRoute());
    }

    public function general(Request $request, AccountLinkReleaser $links, LedgerDataPurger $ledger): View
    {
        $settings = $request->user()->settings;

        return view('settings.general', [
            'settings' => $settings,
            'landingPages' => config('finuoso.landing_pages'),
            'cashFlowTerms' => CashFlowTerms::cases(),
            'timezones' => UserClock::choices($settings->timezone),
            'timezone' => UserClock::zone(),
            'linkedGoals' => $links->linkedGoals(),
            'linkedLineItems' => $links->linkedLineItems(),
            'linkedDebts' => $links->linkedDebts(),
            'linkedRetirementAccounts' => $links->linkedRetirementAccounts(),
            // The guidance off switch is a ViewPreference key rather than a
            // user_settings column, so it is read through the registry and saved
            // by view-prefs.js — not by this tab's own form.
            'guidanceEnabled' => ViewPreference::get('guidance.enabled'),
            // Offered only while the ledger is hidden: the switch is the way
            // to hide it, and this is the separate step that deletes it.
            'hasLedgerData' => ! $settings->accounts_enabled && $ledger->hasData(),
            'ledgerData' => $ledger->summary(),
        ]);
    }

    /**
     * Delete what the Accounts switch only hid — see App\Services\LedgerDataPurger.
     *
     * Refused while Accounts is on, the server half of the page offering it only
     * once the ledger is off: deleting a ledger the user is still looking at is
     * what the ledger's own delete actions are for.
     */
    public function destroyLedgerData(Request $request, LedgerDataPurger $ledger): RedirectResponse|JsonResponse
    {
        if ($request->user()->settings->accounts_enabled) {
            throw ValidationException::withMessages([
                'accounts_enabled' => 'Turn accounts and transactions off before deleting them.',
            ]);
        }

        $ledger->purge();

        if ($request->expectsJson()) {
            return response()->json(['deleted' => true]);
        }

        return redirect()->route('settings.general')->with('status', 'Accounts and transactions deleted.');
    }

    public function updateGeneral(Request $request, AccountLinkReleaser $links): RedirectResponse|JsonResponse
    {
        $validated = $request->validate([
            'landing_page' => ['required', Rule::in(array_keys(config('finuoso.landing_pages')))],
            'accounts_enabled' => ['required', 'boolean'],
            'cash_flow_terms' => ['required', Rule::enum(CashFlowTerms::class)],
            'release_links' => ['sometimes', 'boolean'],
            // `sometimes`, unlike its neighbors: this arrived after the endpoint
            // did, and a caller that predates it — or any of the existing tests —
            // must leave the stored value alone rather than reset it to false.
            'release_emails' => ['sometimes', 'boolean'],
            'bank_emails' => ['sometimes', 'boolean'],
            'digest_emails' => ['sometimes', 'boolean'],
            'timezone' => ['sometimes', 'string', 'max:64', 'timezone:all_with_bc'],
        ]);

        // Disabling Accounts is blocked while other features still read values out
        // of the ledger. The page renders the offending rows into a confirm modal,
        // whose submit sets release_links; this re-check is the server-side half.
        if (! $validated['accounts_enabled'] && $links->hasLinks()) {
            if (empty($validated['release_links'])) {
                throw ValidationException::withMessages([
                    'accounts_enabled' => 'Some savings goals, debts, insurance items or retirement accounts still take '
                        .'their values from a ledger account. Release those links first.',
                ]);
            }

            $links->release();
        }

        $settings = UserSetting::query()->firstOrNew(['user_id' => CurrentUser::id()]);
        $settings->landing_page = $validated['landing_page'];
        $settings->accounts_enabled = $validated['accounts_enabled'];
        $settings->release_emails = $validated['release_emails'] ?? $settings->release_emails;
        $settings->bank_emails = $validated['bank_emails'] ?? $settings->bank_emails;
        $settings->digest_emails = $validated['digest_emails'] ?? $settings->digest_emails;
        $settings->cash_flow_terms = $validated['cash_flow_terms'];
        $settings->timezone = $validated['timezone'] ?? $settings->timezone;
        $this->store($request, $settings);

        if ($request->expectsJson()) {
            return response()->json([
                'landing_page' => $settings->landing_page,
                'accounts_enabled' => $settings->accounts_enabled,
                'release_emails' => $settings->release_emails,
                'bank_emails' => $settings->bank_emails,
                'digest_emails' => $settings->digest_emails,
                'cash_flow_terms' => $settings->cash_flow_terms->value,
                'timezone' => $settings->timezone,
            ]);
        }

        return redirect()->route('settings.general')->with('status', 'General settings saved.');
    }

    /**
     * The zone the reader's browser reports, saved once (resources/js/timezone.js).
     *
     * Only ever fills a blank: a zone already kept was either picked in Settings
     * or reported earlier, and a browser on a trip must not move somebody's month
     * end. Answers with whatever is kept, so a tab that lost the race says so.
     */
    public function detectTimezone(Request $request): JsonResponse
    {
        $validated = $request->validate(['timezone' => ['required', 'string', 'max:64', 'timezone:all_with_bc']]);

        $settings = UserSetting::query()->firstOrNew(['user_id' => CurrentUser::id()]);
        if ($settings->timezone === null) {
            $settings->timezone = $validated['timezone'];
            $this->store($request, $settings);
        }

        return response()->json(['timezone' => $settings->timezone]);
    }

    public function appearance(Request $request): View
    {
        return view('settings.appearance', [
            'settings' => $request->user()->settings,
            'colorModes' => ColorMode::cases(),
            'densities' => Density::cases(),
            'categorySorts' => CategorySort::cases(),
        ]);
    }

    /**
     * Also the endpoint the navbar's light/dark toggle posts to, which is why it
     * answers JSON for an AJAX caller instead of only redirecting.
     */
    public function updateAppearance(Request $request): RedirectResponse|JsonResponse
    {
        $validated = $request->validate([
            'theme' => ['required', Rule::enum(ColorMode::class)],
            'density' => ['sometimes', Rule::enum(Density::class)],
            'category_sort' => ['sometimes', Rule::enum(CategorySort::class)],
        ]);

        $settings = UserSetting::query()->firstOrNew(['user_id' => CurrentUser::id()]);
        $settings->theme = $validated['theme'];
        $settings->density = $validated['density'] ?? $settings->density;
        $settings->category_sort = $validated['category_sort'] ?? $settings->category_sort;
        $this->store($request, $settings);

        if ($request->expectsJson()) {
            return response()->json([
                'theme' => $settings->theme->value,
                'density' => $settings->density->value,
                'category_sort' => $settings->category_sort->value,
            ]);
        }

        return redirect()->route('settings.appearance')->with('status', 'Appearance saved.');
    }

    /**
     * One endpoint for every per-view display toggle — see App\Support\ViewPreference.
     *
     * JSON-only, for the reason the Budget Planner's amount dropdown was before it
     * folded in here: these controls live on the page they act on, so there is no
     * page to redirect back to, unlike updateAppearance's dual-purpose form.
     *
     * The key is validated first because it decides how the value is validated —
     * a bool for a toggle, the enum's own cases for a choice.
     */
    public function updateViewPreference(Request $request): JsonResponse
    {
        $request->validate(['key' => ['required', 'string', Rule::in(ViewPreference::keys())]]);
        $key = (string) $request->input('key');

        $validated = $request->validate(['value' => ViewPreference::rule($key)]);

        $settings = UserSetting::query()->firstOrNew(['user_id' => CurrentUser::id()]);
        $settings->view_preferences = [
            ...$settings->view_preferences ?? [],
            $key => ViewPreference::normalize($key, $validated['value']),
        ];
        $this->store($request, $settings);

        // Read back through the registry rather than echoing what was posted, so
        // the response is what the next page load will actually render. This is
        // what store()'s setRelation() buys — without it this would be stale.
        return response()->json(['key' => $key, 'value' => ViewPreference::get($key)]);
    }

    public function about(): View
    {
        return view('settings.about', ['about' => config('finuoso.about')]);
    }

    /**
     * Save, then hand the fresh row back to the authenticated user. The saved model
     * is a different instance from the one User::settings() already resolved, so
     * without this anything reading the preference later in the same request — the
     * layout, CurrentUser::accountsEnabled() — would still see the old values.
     */
    private function store(Request $request, UserSetting $settings): void
    {
        $settings->save();
        $request->user()->setRelation('settings', $settings);
    }
}
