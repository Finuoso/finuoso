<?php

namespace App\Http\Controllers;

use App\Enums\RetirementTaxTreatment;
use App\Http\Controllers\Concerns\ValidatesAllocations;
use App\Models\Account;
use App\Models\Category;
use App\Models\RetirementAccount;
use App\Services\GuidanceEvaluator;
use App\Support\CurrentUser;
use App\Support\NumericInput;
use App\Support\UnlinkedInvestments;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

class RetirementAccountController extends Controller
{
    use ValidatesAllocations;

    public function store(Request $request, GuidanceEvaluator $guidance): RedirectResponse
    {
        RetirementAccount::query()->create($this->validated($request));

        // Linking is the answer to retirement-ledger-unlinked, here and in the
        // two writes below, so each drops the cached guidance. See the guidance
        // cache rule in docs/guidance-framework.md.
        $guidance->forget($request->user());

        return redirect()->route('retirement.accounts')->with('status', 'Account added.');
    }

    public function update(Request $request, RetirementAccount $account, GuidanceEvaluator $guidance): RedirectResponse
    {
        $this->authorizeAccount($account);
        $account->update($this->validated($request, $account));
        $guidance->forget($request->user());

        return redirect()->route('retirement.accounts')->with('status', 'Account updated.');
    }

    /**
     * Link an investment ledger to a retirement account already here, both chosen
     * by the reader from the Accounts tab's list. It writes what saving the
     * account's own form with that ledger picked would: the link, and the
     * balance the ledger reads now.
     */
    public function link(Request $request, GuidanceEvaluator $guidance): RedirectResponse
    {
        $ledgers = UnlinkedInvestments::ledgers();
        $accounts = UnlinkedInvestments::retirementAccounts();

        $validated = $request->validate([
            'account_id' => ['required', 'integer', Rule::in($ledgers->modelKeys())],
            'retirement_account_id' => ['required', 'integer', Rule::in($accounts->modelKeys())],
        ], [
            'account_id.*' => 'Choose an investment account that is not linked yet.',
            'retirement_account_id.*' => 'Choose a retirement account that is not linked yet.',
        ]);

        $ledger = $ledgers->find((int) $validated['account_id']);
        $account = $accounts->find((int) $validated['retirement_account_id']);
        $account->update(['account_id' => $ledger->id, 'balance' => $ledger->heldBalance()]);
        $guidance->forget($request->user());

        return redirect()->route('retirement.accounts')
            ->with('status', "{$ledger->name} is linked to {$account->name}. Net worth counts it once.");
    }

    /**
     * "Not for retirement": the reader's answer for an investment ledger on the
     * Accounts tab. It moves no figure. It is taken back by the ledger's own Edit
     * form, or by linking the ledger after all.
     */
    public function decline(Request $request, GuidanceEvaluator $guidance): RedirectResponse
    {
        $ledgers = UnlinkedInvestments::ledgers();

        $validated = $request->validate([
            'account_id' => ['required', 'integer', Rule::in($ledgers->modelKeys())],
        ], ['account_id.*' => 'Choose an investment account that is not linked yet.']);

        $ledger = $ledgers->find((int) $validated['account_id']);
        $ledger->markNotForRetirement(true);
        $guidance->forget($request->user());

        return redirect()->route('retirement.accounts')->with(
            'status',
            "{$ledger->name} is marked as not for retirement. To change that, edit it on the Accounts page.",
        );
    }

    public function destroy(RetirementAccount $account): RedirectResponse
    {
        $this->authorizeAccount($account);
        $account->delete();

        return redirect()->route('retirement.accounts')->with('status', 'Account removed.');
    }

    private function validated(Request $request, ?RetirementAccount $account = null): array
    {
        $request->merge(NumericInput::sanitizeFields($request->all(), [
            'balance', 'monthly_contribution', 'employer_match_monthly', 'employer_match_rate_pct', 'expected_return_pct',
        ]));

        $ledger = $this->ledger($request, $account);

        $validator = Validator::make($request->all(), [
            'name' => [
                'required', 'string', 'max:60',
                Rule::unique('retirement_accounts', 'name')
                    ->where('user_id', CurrentUser::id())
                    ->ignore($account?->id),
            ],
            // The debt link's rule. Prohibited with Accounts off, so a posted id
            // cannot link past a hidden picker; unique, because two retirement
            // accounts on one ledger would count its money twice. The account's
            // own current ledger stays acceptable if it has since been retyped,
            // or saving anything else about the account would drop the link.
            'account_id' => [
                CurrentUser::accountsEnabled() ? 'nullable' : 'prohibited', 'integer',
                Rule::unique('retirement_accounts', 'account_id')->ignore($account?->id),
                Rule::in(Account::visible()->investment()->pluck('id')->push($account?->account_id)->filter()),
            ],
            // While linked the ledger states the balance, so a posted one is
            // dropped unread rather than validated and then replaced.
            'balance' => $ledger !== null
                ? ['exclude']
                : ['required', 'numeric', 'min:0', 'max:99999999999'],
            'monthly_contribution' => ['required', 'numeric', 'min:0', 'max:999999'],
            'employer_match_monthly' => ['required', 'numeric', 'min:0', 'max:999999'],
            // `sometimes`: a caller posting the older form keeps the stored
            // rate (100% for a new account). See the match rule.
            'employer_match_rate_pct' => ['sometimes', 'numeric', 'min:0', 'max:300'],
            // `sometimes`: absent keeps what the account says (pre-tax for a new one).
            'tax_treatment' => ['sometimes', Rule::enum(RetirementTaxTreatment::class)],
            // Nullable now, and null is the ordinary state: it means "work the
            // rate out from the mix". `required_without:allocation` is what
            // stops an account stating neither, which would project flat and
            // silently understate everything — the defect
            // RetirementReturnUnsetRule exists to argue with.
            //
            // max:30 deliberately stays where it was. Tightening it to the
            // all-stock ceiling would reject figures already saved and refuse a
            // deliberate override, and an override is a legitimate thing to
            // want. The ceiling argument is made by the inline check and by
            // RetirementReturnOptimisticRule, which persuade rather than block;
            // validation stays a bound rather than an opinion.
            'expected_return_pct' => ['nullable', 'required_without:allocation', 'numeric', 'min:0', 'max:30'],
            // A mix is three numbers that must add to 100. The rule, the sum
            // check below and the blank-means-null pass are all in
            // ValidatesAllocations, which carries the reasoning for each.
            // The debt link's rule plus one narrowing: only a category the
            // budget subtracts may fund a contribution, so the picker offers
            // no Cash In line and the server refuses one posted anyway. The
            // scope is the same one the picker renders from, so the two cannot
            // disagree about what is on offer and what is accepted.
            'category_id' => [
                'nullable', 'integer',
                Rule::exists('categories', 'id')->where('user_id', CurrentUser::id()),
                Rule::in(Category::forUser()->moneyOut()->pluck('id')),
            ],
        ] + $this->allocationRules('allocation'), [
            'account_id.unique' => 'That ledger is already linked to another retirement account.',
            'account_id.in' => 'Choose one of your investment accounts.',
        ]);

        $validator->after(fn ($validator) => $this->checkAllocationSum(
            $validator,
            $request->input('allocation'),
            'allocation',
            'The stocks, bonds and cash shares must add up to 100%.',
        ));

        $data = $this->normalized($validator->validate());

        return $ledger === null ? $data : ['balance' => $ledger->heldBalance()] + $data;
    }

    /**
     * The ledger this save takes its balance from, or null when the balance is
     * typed. A form that does not carry the field at all leaves the stored link
     * standing, so it is the stored link that answers. An id that is not one of
     * the user's own ledgers finds nothing here and is refused by the rules.
     */
    private function ledger(Request $request, ?RetirementAccount $account): ?Account
    {
        $id = $request->exists('account_id') ? $request->input('account_id') : $account?->account_id;

        return is_numeric($id) ? Account::visible()->find((int) $id) : null;
    }

    /**
     * Blank means null, for both halves of the investment question.
     *
     * The return field is left empty by anyone who wants the mix to answer, and
     * an empty allocation is what a form posts when nobody touched it. Storing
     * either as a real value would defeat the whole nullable arrangement: a zero
     * rate reads as "projected at nothing" and a zeroed mix would normalize to
     * all-cash, both of which are claims the user did not make. The mix half is
     * ValidatesAllocations'; the rate half is this method's own.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function normalized(array $data): array
    {
        if (($data['expected_return_pct'] ?? null) === '') {
            $data['expected_return_pct'] = null;
        }

        return $this->normalizedAllocation($data, 'allocation');
    }

    private function authorizeAccount(RetirementAccount $account): void
    {
        abort_unless($account->user_id === CurrentUser::id(), 404);
    }
}
