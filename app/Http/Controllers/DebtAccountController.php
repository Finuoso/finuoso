<?php

namespace App\Http\Controllers;

use App\Enums\BalanceReadingKind;
use App\Enums\ChargeStat;
use App\Guidance\FollowThrough;
use App\Models\Account;
use App\Models\Asset;
use App\Models\Category;
use App\Models\DebtAccount;
use App\Models\DebtBalanceReading;
use App\Services\CardChargeObserver;
use App\Services\DebtMonthlyAmount;
use App\Services\DebtPayoffCalculator;
use App\Services\GuidanceEvaluator;
use App\Support\ChargeDerivation;
use App\Support\ChargeNotice;
use App\Support\CurrentUser;
use App\Support\DebtFigureRules;
use App\Support\NumericInput;
use App\Support\PayoffConstraintNotice;
use App\Support\UserClock;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class DebtAccountController extends Controller
{
    public function __construct(private CardChargeObserver $observer) {}

    public function store(Request $request, GuidanceEvaluator $guidance): RedirectResponse
    {
        DB::transaction(function () use ($request) {
            $debt = DebtAccount::query()->create($this->validated($request));
            DebtBalanceReading::record($debt, BalanceReadingKind::Reported);
        });

        // Adding the debt is the answer to debt-unplanned, and linking one is
        // too, so both drop the cached guidance: the dashboard went on saying
        // the advisor did not know about a loan that had just been entered.
        // See the guidance cache rule in docs/guidance-framework.md.
        $guidance->forget($request->user());

        return redirect()->route('debt-advisor.debts')->with('status', 'Debt added.');
    }

    public function update(
        Request $request,
        DebtAccount $debt,
        FollowThrough $followThrough,
        GuidanceEvaluator $guidance,
        DebtMonthlyAmount $amount,
    ): RedirectResponse {
        $this->authorizeDebt($debt);
        $data = $this->validated($request, $debt);
        $moved = DB::transaction(function () use ($debt, $data, $amount) {
            $before = clone $debt;
            $debt->update($data);

            return $amount->moveFor($before, $debt);
        });

        // Pressing Save is a confirmation even when nothing moved, and
        // DebtBalancesStaleRule reads debt_accounts.updated_at as "when did
        // anybody last vouch for these figures". Eloquent skips the write for a
        // clean model, so ask explicitly — one extra UPDATE on an action taken
        // by hand. SavingsGoalController::update() has done this since the
        // revisit nudge shipped; this is the debt half, and it matters more,
        // because the edit modal is the door people already use.
        if (! $debt->wasChanged()) {
            $debt->touch();
        }

        // Unchanged or not, the reader has just vouched for this balance today,
        // which is what a reading is. See App\Support\DebtProgress.
        DebtBalanceReading::record($debt, BalanceReadingKind::Reported);

        $guidance->forget($request->user());

        return redirect()->route('debt-advisor.debts')->with('status', $followThrough->status($request, trim('Debt updated. '.$moved)));
    }

    public function destroy(DebtAccount $debt): RedirectResponse
    {
        // owns() rather than authorizeDebt(): a *closed* debt must still be
        // deletable. Closing is "this is finished", deleting is "I do not want
        // the record" — the Finished section offers both, and routing the
        // second through Reopen first would be a step for nothing.
        $this->owns($debt);
        $debt->delete();

        return redirect()->route('debt-advisor.debts')->with('status', 'Debt removed.');
    }

    /**
     * What the payoff constraints on a debt being edited demand of it, as JSON,
     * for the edit-debt modal's live sentence.
     *
     * Deliberately answers about an **unsaved** DebtAccount built from whatever
     * is currently typed, so it serves a debt that does not exist yet and never
     * has to be reconciled against a stored row. Nothing here writes or reads
     * the database, and no debt id is involved, so there is nothing to
     * authorize beyond the route's own auth middleware.
     *
     * Validation is lenient on purpose — this fires while the user is still
     * typing, and a half-filled form should get an answer or a quiet null,
     * never a 422. The one strict field is the balance, since every figure
     * below is derived from it.
     *
     * This is not a counter-example to the analyzer's deliberately-unbuilt JSON
     * recompute endpoint: that one was refused because it would have fetched a
     * 64-point sweep on every slider drag. This is one closed-form solve behind
     * a debounce.
     */
    public function requirement(Request $request, DebtPayoffCalculator $calculator): JsonResponse
    {
        $request->merge(NumericInput::sanitizeFields($request->all(), [
            'balance', 'apr_pct', 'promo_apr_pct', 'minimum_payment', 'balance_target',
        ]));

        $data = $request->validate([
            'balance' => ['required', 'numeric', 'min:0', 'max:99999999'],
            'apr_pct' => ['nullable', 'numeric', 'min:0', 'max:100'],
            'promo_apr_pct' => ['nullable', 'numeric', 'min:0', 'max:100'],
            'promo_ends_on' => ['nullable', 'date'],
            'deferred_interest' => ['nullable', 'boolean'],
            'minimum_payment' => ['nullable', 'numeric', 'min:0', 'max:999999'],
            'balance_target' => ['nullable', 'numeric', 'min:0'],
            'pay_by_date' => ['nullable', 'date'],
        ]);

        // A target at or above the balance is what the save rules reject with
        // `lt:balance`; here it is simply not a constraint yet, so it reads as
        // absent rather than as an error the user has not finished making.
        $target = $data['balance_target'] ?? null;
        if ($target !== null && (float) $target >= (float) $data['balance']) {
            $target = null;
        }

        $debt = new DebtAccount([
            'name' => 'preview',
            'balance' => $data['balance'],
            'apr_pct' => $data['apr_pct'] ?? 0,
            'promo_apr_pct' => $data['promo_apr_pct'] ?? null,
            'promo_ends_on' => $data['promo_ends_on'] ?? null,
            'deferred_interest' => $request->boolean('deferred_interest'),
            'minimum_payment' => $data['minimum_payment'] ?? 0,
            'balance_target' => $target,
            'pay_by_date' => $data['pay_by_date'] ?? null,
        ]);

        $requirement = $calculator->payByRequirement($debt);

        return response()->json(
            $requirement + ['notice' => PayoffConstraintNotice::of($requirement, $debt->pay_by_date)->toArray()],
        );
    }

    /**
     * What a linked card's ledger shows it taking on each month, as JSON, for
     * the edit-debt modal's charge control.
     *
     * Read fresh on every open rather than server-rendered with the page, for
     * the reason the picker's `data-balance` is read fresh: the stored figure
     * is only as new as the last save, and re-opening Edit is what surfaces
     * drift. A null observation (no transactions in the window at all) is not
     * an error — the modal renders "we have not seen this card used" and offers
     * no forecast, which is a different statement from a forecast of zero.
     */
    public function chargeObservation(Account $account, CardChargeObserver $observer): JsonResponse
    {
        abort_unless($account->user_id === CurrentUser::id(), 404);

        $observation = $observer->observe($account);

        return response()->json([
            'observation' => $observation?->toArray(),
            'notice' => ChargeNotice::forObservation($observation)?->toArray(),
        ]);
    }

    private function validated(Request $request, ?DebtAccount $debt = null): array
    {
        $request->merge(NumericInput::sanitizeFields($request->all(), [
            'balance', 'apr_pct', 'promo_apr_pct', 'minimum_payment', 'balance_target', 'charge_basis', 'asset_value',
        ]));

        // "What this loan pays for" names an asset the user owns, or says
        // "a new one" and carries its fields as asset_name/kind/value, checked
        // by the same rules the assets page uses. Validated together with the
        // debt so every error lands at once; the asset is only written once
        // everything else has passed (withAsset()).
        $newAsset = $request->input('asset_id') === 'new';

        // A charge forecast only means anything for a debt that names a ledger
        // account to read. Resolved before validation because it decides
        // whether three fields are accepted at all, and re-checked against the
        // user's own accounts afterwards.
        $linkable = CurrentUser::accountsEnabled() && $request->filled('account_id');

        $data = $request->validate([
            'name' => [
                'required', 'string', 'max:60',
                Rule::unique('debt_accounts', 'name')
                    ->where('user_id', CurrentUser::id())
                    ->ignore($debt?->id),
            ],
            // From the scope the picker renders, so what is offered and what is
            // accepted cannot disagree.
            'category_id' => [
                'nullable', 'integer',
                Rule::exists('categories', 'id')->where('user_id', CurrentUser::id()),
                Rule::in(Category::forUser()->paysDebt()->pluck('id')),
            ],
            // Not just unavailable in the UI: with Accounts off a posted id must
            // be refused, or a debt could be re-linked to a ledger the user
            // cannot see (the Accounts-off rule). Unique per account — two
            // debts linked to the same card would double-count one real
            // balance — ignoring this debt's own current link on an update.
            'account_id' => [
                CurrentUser::accountsEnabled() ? 'nullable' : 'prohibited', 'integer',
                Rule::exists('accounts', 'id')->where('user_id', CurrentUser::id()),
                Rule::unique('debt_accounts', 'account_id')->ignore($debt?->id),
            ],
            'balance' => ['required', 'numeric', 'min:0', 'max:99999999'],
            'apr_pct' => ['required', 'numeric', 'min:0', 'max:100'],
            'promo_apr_pct' => ['nullable', 'numeric', 'min:0', 'max:100', 'required_with:promo_ends_on'],
            'promo_ends_on' => ['nullable', 'date', 'required_with:promo_apr_pct'],
            // Only meaningful alongside a promo, and the model reads it that
            // way; storing it regardless keeps the checkbox's state when a
            // promo is cleared and re-added.
            'deferred_interest' => ['nullable', 'boolean'],
            'regular_payment_only' => ['nullable', 'boolean'],
            'minimum_payment' => ['required', 'numeric', 'gt:0', 'max:999999'],
            // The charge forecast's working, never its result: monthly_charge
            // is recomputed below from basis × pct and a posted one is ignored,
            // the same "the stored total is not trusted" rule the retirement
            // spend worksheet keeps. Both are prohibited without a linked
            // account for the reason account_id itself is prohibited with
            // Accounts off — a forecast is derived from a ledger, and one
            // posted past a hidden control would be derived from nothing.
            // `prohibited` does not exempt sibling rules the way `nullable`
            // does — a `null` value still has to satisfy `numeric`/`integer`/
            // the enum rule, and would fail them. So the two branches carry
            // entirely different rule sets rather than swapping one word.
            'charge_basis' => $linkable
                ? ['nullable', 'numeric', 'min:0', 'max:999999']
                : ['prohibited'],
            'charge_pct' => $linkable
                ? ['nullable', 'integer', 'min:0', 'max:200']
                : ['prohibited'],
            'charge_stat' => $linkable
                ? ['nullable', Rule::enum(ChargeStat::class)]
                : ['prohibited'],
            'balance_target' => ['nullable', 'numeric', 'min:0', 'lt:balance'],
            'pay_by_date' => ['nullable', 'date', 'after:'.UserClock::today()->toDateString()],
            // Not unique: a mortgage and a home-equity line share one house.
            'asset_id' => $newAsset
                ? ['required']
                : ['nullable', 'integer', Rule::exists('assets', 'id')->where('user_id', CurrentUser::id())],
        ] + ($newAsset ? Asset::rules(prefix: 'asset_') : []), [
            'pay_by_date.after' => 'The pay by date must be a date after today.',
        ]) + ['deferred_interest' => false];
        $data['deferred_interest'] = $request->boolean('deferred_interest');
        $data['regular_payment_only'] = $request->boolean('regular_payment_only');

        // The modal locks the balance field to the linked account's figure, but
        // a locked field is still a client-supplied value — the server is what
        // actually makes it authoritative, the same trust boundary every other
        // money field in the app crosses at the request rather than the UI.
        $account = empty($data['account_id']) ? null : Account::forUser()->find($data['account_id']);

        if ($account !== null) {
            $data['balance'] = $account->owedBalance();
        }

        // Shared with the balance review, which is a second writer onto the
        // same two columns — see App\Support\DebtFigureRules for why the check
        // sits against the final balance rather than on the posted field.
        DebtFigureRules::assertMinimumFitsBalance(
            (float) $data['balance'],
            (float) $data['minimum_payment'],
            'minimum_payment',
        );

        return $this->withAsset($this->withChargeForecast($data, $account, $debt));
    }

    /**
     * Create the asset a "new one" choice described, and point the debt at it.
     * Last, so a debt refused by any rule above leaves no orphan asset behind;
     * store() and update() run inside a transaction, so a debt refused by the
     * write itself (the row quota) takes the asset with it.
     */
    private function withAsset(array $data): array
    {
        $fields = ['name' => $data['asset_name'] ?? null, 'kind' => $data['asset_kind'] ?? null, 'value' => $data['asset_value'] ?? null];
        unset($data['asset_name'], $data['asset_kind'], $data['asset_value']);

        if (($data['asset_id'] ?? null) === 'new') {
            $data['asset_id'] = Asset::query()->create($fields)->id;
        }

        return $data;
    }

    /**
     * Turn the posted dial into the stored figure and its working.
     *
     * **The charge-basis rule lives here.** monthly_charge is `basis × pct`,
     * computed at write time and stored as dollars, so the engine never sees a
     * percentage. Re-opening the modal renders the *stored* basis and the
     * *stored* percentage, so saving an untouched form writes the number it
     * read — without that, "reduce to 40%" would be re-applied to a fresh
     * observation on every save and would trim another 40% off a figure it had
     * already shaped.
     *
     * That is also why the observation is re-read only when the basis actually
     * moved: `observed_on` dates the basis, so it changes exactly when the
     * basis does. A hand-typed figure arrives as its own basis at 100% and
     * carries no months, which is the honest record of where it came from.
     */
    private function withChargeForecast(array $data, ?Account $account, ?DebtAccount $debt): array
    {
        $basis = $data['charge_basis'] ?? null;
        $pct = $data['charge_pct'] ?? null;
        $stat = ChargeStat::tryFrom((string) ($data['charge_stat'] ?? ''));
        unset($data['charge_basis'], $data['charge_pct'], $data['charge_stat']);

        // No link, or nothing asked for: the debt models no charges. Cleared
        // rather than left behind, so unlinking a card cannot leave a forecast
        // projecting from a ledger the debt no longer names.
        if ($account === null || $basis === null || (float) $basis <= 0) {
            return $data + ['monthly_charge' => null, 'charge_derivation' => null];
        }

        $stored = $debt?->chargeDerivation() ?? ChargeDerivation::empty();
        $rebased = abs((float) $basis - $stored->basis) > 0.005;

        $observation = $rebased ? $this->observer->observe($account) : null;

        $derivation = ChargeDerivation::make(
            basis: (float) $basis,
            pct: $pct === null ? 100 : (int) $pct,
            stat: $stat ?? $stored->stat,
            months: $rebased ? ($observation?->months ?? []) : $stored->months,
            observedOn: $rebased ? $observation?->windowEnd : $stored->observedOn,
            accountId: $account->id,
        );

        return $data + [
            'monthly_charge' => $derivation->figure(),
            'charge_derivation' => $derivation->toArray(),
        ];
    }

    /**
     * A closed debt is not editable, and 404 rather than 403 is the same answer
     * EnsureAccountsEnabled gives: from here it is simply not a thing you can do
     * this to. Its Edit button is Reopen instead.
     *
     * Cheaper than the alternative, which is making the save rules answer for a $0
     * row — `minimum_payment` is required|gt:0 and `balance_target` is
     * lt:balance, and the cleared-debt exemption a few lines up already records
     * how awkward that is to reason about.
     */
    private function authorizeDebt(DebtAccount $debt): void
    {
        $this->owns($debt);
        abort_if($debt->isClosed(), 404);
    }

    private function owns(DebtAccount $debt): void
    {
        abort_unless($debt->user_id === CurrentUser::id(), 404);
    }
}
