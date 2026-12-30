<?php

namespace App\Http\Controllers;

use App\BankSync\ConnectionsPanel;
use App\BankSync\OpeningBalance;
use App\Enums\AccountType;
use App\Models\Account;
use App\Services\GuidanceEvaluator;
use App\Support\CspAllowances;
use App\Support\CurrentUser;
use App\Support\NumericInput;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

class AccountController extends Controller
{
    use Concerns\SavesListOrder;

    public function index(ConnectionsPanel $bankSync, CspAllowances $csp): View
    {
        $accounts = Account::forUser()
            ->withSum('transactions', 'amount')
            ->withCount('transactions')
            ->with('retirementAccount')
            // By type until the reader has dragged one, and in their order after.
            ->orderByDesc('active')
            ->when(Account::forUser()->whereNotNull('sort_order')->doesntExist(), fn ($query) => $query->orderBy('type'))
            ->ordered()
            ->get();

        $panel = $bankSync->for(CurrentUser::get());
        // A provider widget drawn on the card brings its own script and frame;
        // this page's policy alone admits them (the CSP rule's one extension).
        $csp->allow($panel['csp']);

        return view('accounts.index', [
            'accounts' => $accounts,
            // One open account has no order to put it in.
            'reorderable' => $accounts->where('active', true)->count() > 1,
            'bankSync' => $panel,
        ]);
    }

    public function store(Request $request, GuidanceEvaluator $guidance): RedirectResponse
    {
        $validated = $this->validated($request);
        $account = Account::query()->create($validated + ['balance_as_of' => $validated['started_on']]);
        $this->answerRetirement($request, $account, $guidance);

        return redirect()->route('accounts.index')->with('status', 'Account created.');
    }

    public function update(Request $request, Account $account, GuidanceEvaluator $guidance): RedirectResponse
    {
        $this->authorizeAccount($account);
        $account->fill($this->validated($request, $account));
        // The form states one balance and one date, so changing either states
        // both again. Any other edit posts them back as they were, and must
        // leave the day the balance was stated for alone (the opening-balance
        // rule in docs/bank-sync-rules.md).
        DB::transaction(function () use ($account) {
            if ($account->isDirty(['starting_balance', 'started_on'])) {
                $account->balance_as_of = $account->started_on;
                OpeningBalance::restate($account);
            }
            $account->save();
        });
        $this->answerRetirement($request, $account, $guidance);

        return redirect()->route('accounts.index')->with('status', 'Account updated.');
    }

    /** The open accounts in the reader's order: what the page draws handles for. */
    public function order(Request $request): JsonResponse
    {
        return $this->saveListOrder($request, Account::forUser()->where('active', true),
            'The account list is out of date — reload the page.');
    }

    public function close(Account $account): RedirectResponse
    {
        $this->authorizeAccount($account);
        $account->update(['active' => false]);

        return redirect()->route('accounts.index')->with('status', 'Account marked closed.');
    }

    public function destroy(Account $account): RedirectResponse
    {
        $this->authorizeAccount($account);
        DB::transaction(fn () => $account->delete());

        return redirect()->route('accounts.index')->with('status', 'Account deleted.');
    }

    /**
     * "Not for retirement", from the form's checkbox: the ledger's side of the
     * answer the retirement Accounts tab asks for. Read only for an investment
     * account that is not linked, the two things the form draws it for, and only
     * when posted, so no other caller of this form can answer it.
     */
    private function answerRetirement(Request $request, Account $account, GuidanceEvaluator $guidance): void
    {
        if (! $request->has('not_for_retirement')
            || $account->type !== AccountType::Investment
            || $account->retirementAccount()->exists()) {
            return;
        }

        $account->markNotForRetirement($request->boolean('not_for_retirement'));

        // The answer to retirement-ledger-unlinked. See the guidance cache rule.
        if ($account->wasChanged('not_for_retirement_at')) {
            $guidance->forget($request->user());
        }
    }

    private function validated(Request $request, ?Account $account = null): array
    {
        $request->merge(NumericInput::sanitizeFields($request->all(), ['starting_balance']));

        return $request->validate([
            'name' => [
                'required', 'string', 'max:60',
                Rule::unique('accounts')
                    ->where('user_id', CurrentUser::id())
                    ->ignore($account?->id),
            ],
            'type' => ['required', Rule::enum(AccountType::class)],
            'institution' => ['nullable', 'string', 'max:60'],
            'starting_balance' => ['required', 'numeric', 'min:-999999999', 'max:999999999'],
            'started_on' => ['required', 'date'],
            'active' => ['boolean'],
            'show_in_menu' => ['boolean'],
        ]) + [
            // An unchecked box posts nothing, so validate() never sees the key —
            // the union supplies the false these two would otherwise keep.
            'active' => $request->boolean('active'),
            'show_in_menu' => $request->boolean('show_in_menu'),
        ];
    }

    private function authorizeAccount(Account $account): void
    {
        abort_unless($account->user_id === CurrentUser::id(), 404);
    }
}
