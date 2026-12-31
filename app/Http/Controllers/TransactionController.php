<?php

namespace App\Http\Controllers;

use App\BankSync\BankBalance;
use App\Bills\BillMatcher;
use App\Bills\PaycheckRecorder;
use App\Enums\BillDirection;
use App\Enums\BillFrequency;
use App\Enums\RuleMatchField;
use App\Enums\TransactionStatus;
use App\Exceptions\CodedHttpException;
use App\Http\Resources\TransactionResource;
use App\Models\Account;
use App\Models\Bill;
use App\Models\Category;
use App\Models\CategoryRule;
use App\Models\Transaction;
use App\Services\LedgerRuleService;
use App\Services\TransactionSplitWriter;
use App\Services\TransferService;
use App\Support\CurrentUser;
use App\Support\NumericInput;
use App\Support\PlainTransactionInput;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Number;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class TransactionController extends Controller
{
    public function __construct(
        private readonly TransferService $transfers,
        private readonly TransactionSplitWriter $splits,
        private readonly LedgerRuleService $rules,
        private readonly PaycheckRecorder $paychecks,
        private readonly BillMatcher $matcher,
    ) {}

    public function store(Request $request, Account $account): RedirectResponse
    {
        abort_unless($account->user_id === CurrentUser::id(), 404);

        if ($request->boolean('is_transfer')) {
            $this->refuseTransferSplit($request);
            $validated = $this->validatedTransfer($request, $account);
            $other = Account::forUser()->findOrFail($validated['transfer_account_id']);
            // Direction from the form is relative to this ledger: an outflow
            // sends money to the other account, an inflow pulls from it.
            [$from, $to] = $validated['direction'] === 'inflow' ? [$other, $account] : [$account, $other];
            $this->transfers->create($from, $to, $validated);

            return redirect()->route('ledger.index', $account)->with('status', 'Transfer added.');
        }

        $validated = $this->validated($request);
        $bill = $this->validatedBill($request);
        $added = $bill === null ? 'Transaction added.' : "Transaction added, and {$bill->name} marked paid.";

        if ($this->splitMode($request) === true) {
            $rows = $this->validatedSplits($request, null, (float) $validated['amount']);
            // Nothing was picked: the form disables the picker in split mode, and
            // a new split transaction's dormant category is simply none.
            $validated['category_id'] = null;
            $paycheck = $this->validatedPaycheck($request, $rows, $validated);

            DB::transaction(function () use ($account, $validated, $rows, $paycheck, $bill) {
                $transaction = $account->transactions()->create($validated);
                $this->splits->replace($transaction, $rows);
                $this->recordPaycheck($transaction, $rows, $paycheck);
                $bill === null || $this->matcher->pays($bill, $transaction);
            });

            return redirect()->route('ledger.index', $account)->with('status', $added);
        }

        DB::transaction(function () use ($account, $validated, $bill) {
            $transaction = $account->transactions()->create($validated);
            $bill === null || $this->matcher->pays($bill, $transaction);
        });

        return redirect()->route('ledger.index', $account)->with('status', $added);
    }

    public function update(Request $request, Transaction $transaction): RedirectResponse
    {
        $this->authorizeTransaction($transaction);

        if ($transaction->isTransfer()) {
            $this->refuseTransferSplit($request);
            $this->transfers->update($transaction, $this->validatedTransfer($request, $transaction->account, forUpdate: true));

            return redirect()->route('ledger.index', $transaction->account_id)
                ->with('status', 'Transfer updated.');
        }

        $validated = $this->validated($request);
        $mode = $this->splitMode($request);

        if ($mode === true) {
            $rows = $this->validatedSplits($request, $transaction, (float) $validated['amount']);
            // Dormant while split rows exist, and what comes back if the split
            // is ever removed — splitting never writes it.
            unset($validated['category_id']);
            $paycheck = $this->validatedPaycheck($request, $rows, $validated);

            DB::transaction(function () use ($transaction, $validated, $rows, $paycheck) {
                $transaction->update($validated);
                $this->splits->replace($transaction, $rows);
                $this->recordPaycheck($transaction, $rows, $paycheck);
            });

            return redirect()->route('ledger.index', $transaction->account_id)
                ->with('status', 'Transaction updated.');
        }

        // The dialog's "Always file payees like this" section (the ledger-rule
        // rule in docs/csv-import-rules.md), saved with the row so Cancel writes
        // neither. Not offered on a split row, whose category is dormant, so a
        // posted one there is not a decision anybody made.
        $rule = $mode === null && $transaction->isSplit() ? null : $this->validatedRule($request, $validated);

        if ($mode === false) {
            // An explicit un-split ("Remove split" in the modal): the picker's
            // category, which is the dormant one unless the reader changed it,
            // becomes the operative fact again.
            $status = DB::transaction(function () use ($transaction, $validated, $rule) {
                $transaction->update($validated);
                $this->splits->clear($transaction);

                return $this->saveRule($transaction, $rule);
            });

            return redirect()->route('ledger.index', $transaction->account_id)
                ->with('status', $status);
        }

        // No split_mode at all is a post that did not come from the split
        // editor (a stale form, a hand-rolled request), so it must not disturb
        // a split by omission. Two facts are protected here, both already
        // protected on every other write path — the inline picker 422s on a
        // split row and bulk categorize skips one. A split can never be a
        // transfer (refuseTransferSplit()), so it always reaches this branch.
        if ($transaction->isSplit()) {
            // The stored category_id is dormant while split rows exist and is
            // what comes back if the split is removed — the modal shows it as a
            // read-only summary rather than a picker, and a posted value here
            // (a stale field, a hand-rolled request) is not a decision anybody
            // made.
            unset($validated['category_id']);
            $this->splits->refuseAmountBelowSplits($transaction, (float) $validated['amount']);
        }

        $status = DB::transaction(function () use ($transaction, $validated, $rule) {
            $transaction->update($validated);

            return $this->saveRule($transaction, $rule);
        });

        return redirect()->route('ledger.index', $transaction->account_id)
            ->with('status', $status);
    }

    /**
     * The rule posted beside an edit, or null when the section was not opened.
     * Validated before anything is written. A rule files into the category the
     * dialog's picker holds, so it is refused beside "— Uncategorized —"
     * rather than dropped: the reader opened the section.
     *
     * @param  array{category_id: ?int}  $validated
     * @return ?array{rule: ?CategoryRule, attributes: array{pattern: string, match_field: RuleMatchField, category_id: int}, file_waiting: bool}
     */
    private function validatedRule(Request $request, array $validated): ?array
    {
        if (! $request->boolean('rule.open')) {
            return null;
        }

        $rules = Arr::except(CategoryRule::validationRules(), 'category_id');
        $data = $request->validate(
            [
                'rule.id' => ['nullable', 'integer'],
                ...Arr::prependKeysWith($rules, 'rule.'),
                'rule.file_waiting' => ['sometimes', 'boolean'],
            ],
            [],
            ['rule.pattern' => 'pattern', 'rule.match_field' => 'match'],
        )['rule'];

        if ($validated['category_id'] === null) {
            throw ValidationException::withMessages([
                'category_id' => 'Choose a category for the rule to file into, or leave the rule out.',
            ]);
        }

        return [
            'rule' => isset($data['id']) ? CategoryRule::forUser()->findOrFail($data['id']) : null,
            'attributes' => [
                'pattern' => $data['pattern'],
                'match_field' => RuleMatchField::from($data['match_field']),
                'category_id' => (int) $validated['category_id'],
            ],
            'file_waiting' => (bool) ($data['file_waiting'] ?? false),
        ];
    }

    /**
     * Write the rule, if one came with the edit, and say what happened.
     *
     * @param  ?array{rule: ?CategoryRule, attributes: array{pattern: string, match_field: RuleMatchField, category_id: int}, file_waiting: bool}  $rule
     */
    private function saveRule(Transaction $transaction, ?array $rule): string
    {
        if ($rule === null) {
            return 'Transaction updated.';
        }

        $saved = $this->rules->save(
            $transaction->account,
            $rule['attributes'],
            $rule['rule'],
            $rule['file_waiting'],
            [(int) $transaction->id],
        );

        return 'Transaction updated · '.LedgerRuleService::sentence($saved).'.';
    }

    public function destroy(Transaction $transaction): RedirectResponse
    {
        $this->authorizeTransaction($transaction);

        if (! $transaction->isTransfer()) {
            DB::transaction(fn () => $transaction->delete());
            $status = 'Transaction deleted.';
        } else {
            $other = $transaction->transferPeer?->account?->name;
            $status = $this->transfers->delete($transaction)
                ? 'Transfer deleted.'
                : 'Transaction deleted. The other side stays in '.$other.'.';
        }

        return redirect()->route('ledger.index', $transaction->account_id)->with('status', $status);
    }

    /** Take a transfer's link away and leave two ordinary rows. */
    public function unlink(Transaction $transaction): RedirectResponse
    {
        $this->authorizeTransaction($transaction);
        abort_unless($transaction->isTransfer(), 404);

        $this->transfers->unlink($transaction);

        return redirect()->route('ledger.index', $transaction->account_id)
            ->with('status', 'Unlinked. Both transactions are still in their accounts.');
    }

    public function status(Request $request, Transaction $transaction): JsonResponse
    {
        $this->authorizeTransaction($transaction);

        $validated = $request->validate(['cleared' => ['required', 'boolean']]);

        $transaction->update([
            'status' => $validated['cleared'] ? TransactionStatus::Cleared : TransactionStatus::Uncleared,
        ]);

        // The ledger header's own expressions, so the page can repaint its Cleared
        // figure and the bank's disagreement with it without a reload, and read
        // the same as if it had taken one.
        $account = $transaction->account;
        $clearedBalance = $account->clearedBalance();

        return $this->answer($request, $transaction, [
            'cleared' => $transaction->status === TransactionStatus::Cleared,
            'cleared_balance' => Number::currency($clearedBalance),
            'cleared_balance_class' => $account->type->balanceColorClass($clearedBalance) ?: 'text-muted',
            'bank_drift' => BankBalance::driftNote($account),
        ]);
    }

    public function category(Request $request, Transaction $transaction): JsonResponse
    {
        $this->authorizeTransaction($transaction);
        // The client API's contract (`editable_category`): an app sets a transfer's
        // category on its outgoing row only. The web goes through the service.
        if ($request->is('api/*') && $transaction->isTransfer() && (float) $transaction->amount >= 0) {
            throw new CodedHttpException(422, 'category_not_editable', 'A transfer\'s incoming side takes no category.');
        }
        // A split transaction's own category_id is no longer the operative
        // fact — the inline picker must not overwrite it out from under the
        // split rows that are now the source of truth.
        if ($transaction->isSplit()) {
            throw new CodedHttpException(422, 'category_not_editable', 'A split transaction\'s categories are set on its split rows.');
        }

        $validated = $request->validate([
            'category_id' => [
                'nullable',
                Rule::exists('categories', 'id')->where('user_id', CurrentUser::id()),
            ],
        ]);

        $categoryId = $validated['category_id'] ?? null;
        if (! $transaction->isTransfer()) {
            $transaction->update(['category_id' => $categoryId]);
        } elseif ($request->is('api/*')) {
            // Written on the row the app was shown, so its answer reads back what
            // it sent. A transfer still has only one category.
            DB::transaction(function () use ($transaction, $categoryId) {
                $transaction->update(['category_id' => $categoryId]);
                if ($categoryId !== null) {
                    $transaction->transferPeer?->update(['category_id' => null]);
                }
            });
        } else {
            $this->transfers->categorize($transaction, $categoryId === null ? null : Category::forUser()->findOrFail($categoryId));
        }

        return $this->answer($request, $transaction, [
            'category_id' => $transaction->category_id,
            'category_name' => $transaction->category?->name,
        ]);
    }

    public function memo(Request $request, Transaction $transaction): JsonResponse
    {
        $this->authorizeTransaction($transaction);

        $validated = $request->validate(['memo' => ['nullable', 'string', 'max:255']]);

        $transaction->update(['memo' => $validated['memo']]);

        return $this->answer($request, $transaction, ['memo' => $transaction->memo]);
    }

    /**
     * One act, two answers. The ledger page's inline controls want the fragment
     * they repaint; the client API answers every write with the whole row, in
     * the same `data` envelope as everything else under /api/v1, so a phone
     * never has to merge a partial into its cache. The act itself — validation,
     * authorization, the write — stays one implementation either way (the
     * endpoint-shape rule in docs/api-rules.md).
     *
     * @param  array<string, mixed>  $fragment
     */
    private function answer(Request $request, Transaction $transaction, array $fragment): JsonResponse
    {
        if ($request->is('api/*')) {
            return (new TransactionResource($transaction->refresh()->load('splits')))->response();
        }

        return response()->json($fragment);
    }

    /**
     * The form submits an always-positive amount plus a direction; the signed
     * amount is derived by PlainTransactionInput, which the client API shares.
     */
    private function validated(Request $request): array
    {
        return PlainTransactionInput::validated($request);
    }

    /**
     * A new transfer names its own sides and an existing one has a fixed
     * direction, so transfers validate a set of their own. `transfer_account_id`
     * is the other side and can never be the ledger the form was submitted from;
     * an edit may leave it out, which keeps the other side where it is (the
     * dialog's picker is disabled over a bank record). `change_peer` absent
     * means yes, as every edit did before the choice existed.
     */
    private function validatedTransfer(Request $request, Account $account, bool $forUpdate = false): array
    {
        $request->merge(NumericInput::sanitizeFields($request->all(), ['amount']));

        return $request->validate([
            'date' => ['required', 'date'],
            'payee' => ['nullable', 'string', 'max:120'],
            'change_peer' => ['sometimes', 'boolean'],
            'memo' => ['nullable', 'string', 'max:255'],
            'amount' => ['required', 'numeric', 'gt:0', 'max:999999999'],
            'direction' => [$forUpdate ? 'nullable' : 'required', Rule::in(['inflow', 'outflow'])],
            'category_id' => [
                'nullable',
                Rule::exists('categories', 'id')->where('user_id', CurrentUser::id()),
            ],
            'transfer_account_id' => [
                $forUpdate ? 'nullable' : 'required', 'integer', Rule::notIn([$account->id]),
                Rule::exists('accounts', 'id')->where('user_id', CurrentUser::id()),
            ],
        ]);
    }

    /**
     * The split editor's switch: true posts the split rows as the transaction's
     * categories, false is an explicit "not split" (removing any split rows),
     * and null — the field absent — leaves the split rows exactly as they are.
     * The form always posts 0 or 1; the three-way reading is what keeps a post
     * that never knew about splits from un-splitting a row by omission.
     */
    private function splitMode(Request $request): ?bool
    {
        if (! $request->has('split_mode')) {
            return null;
        }

        $request->validate(['split_mode' => ['boolean']]);

        return $request->boolean('split_mode');
    }

    /**
     * A transfer's amount is a whole-account movement, not a categorizable
     * expense — blocked on both legs, not just the inflow leg the inline
     * category picker locks (an outflow leg's optional category is still the
     * *whole* transfer, not something to slice up).
     */
    private function refuseTransferSplit(Request $request): void
    {
        if ($this->splitMode($request) === true) {
            throw ValidationException::withMessages(['splits' => 'A transfer cannot be split.']);
        }
    }

    /**
     * The split rows posted with the form, checked as one final set against the
     * amount posted beside them — so rebalancing two rows never fails over a
     * total reached mid-edit, and editing the amount and the split in one save
     * is judged against the new amount rather than the stored one. Allocating
     * past the amount is rejected rather than absorbed: the amount is a bank
     * fact, and nothing on the ledger row could surface a stored transaction
     * allocated past it.
     *
     * A row flagged `deduction` is money taken out of a paycheck before it
     * landed: typed and checked as a positive figure like any other, and stored
     * negative, so gross pay less its deductions comes to the deposit. Only a
     * deposit can hold one (the paycheck rule in docs/budget-planner-rules.md).
     *
     * @return array<int, array{id: int|null, category_id: int|null, amount: float}>
     */
    private function validatedSplits(Request $request, ?Transaction $transaction, float $amount): array
    {
        $splits = $request->input('splits', []);
        $splits = array_map(
            fn ($row) => NumericInput::sanitizeFields(is_array($row) ? $row : [], ['amount']),
            is_array($splits) ? $splits : [],
        );
        $request->merge(['splits' => $splits]);

        $validated = $request->validate([
            'splits' => ['required', 'array', 'min:1', 'max:100'],
            // A new transaction has no split rows to name; an existing one may
            // only name its own.
            'splits.*.id' => $transaction
                ? ['nullable', 'integer', 'distinct', Rule::exists('transaction_splits', 'id')->where('transaction_id', $transaction->id)]
                : ['prohibited'],
            'splits.*.category_id' => [
                'nullable',
                Rule::exists('categories', 'id')->where('user_id', CurrentUser::id()),
            ],
            'splits.*.amount' => ['required', 'numeric', 'gt:0', 'max:999999999'],
            'splits.*.deduction' => ['sometimes', 'boolean'],
        ], [
            'splits.required' => 'Give at least one split an amount, or remove the split.',
            'splits.min' => 'Give at least one split an amount, or remove the split.',
        ]);

        $rows = array_map(fn ($row) => [
            'id' => isset($row['id']) ? (int) $row['id'] : null,
            'category_id' => $row['category_id'] ?? null,
            'amount' => ($row['deduction'] ?? false) ? -(float) $row['amount'] : (float) $row['amount'],
        ], array_values($validated['splits']));

        if ($amount < 0 && min(array_column($rows, 'amount')) < 0) {
            throw ValidationException::withMessages([
                'splits' => 'Only a deposit can have paycheck deductions. Remove them, or change this back to a deposit.',
            ]);
        }

        $total = round(array_sum(array_column($rows, 'amount')), 2);
        $target = round(abs($amount), 2);
        if ($total > $target) {
            throw ValidationException::withMessages([
                'splits' => 'The split allocates '.Number::currency($total)
                    .', more than the transaction\'s '.Number::currency($target).'.',
            ]);
        }

        return $rows;
    }

    /** The bill *Record payment* opened this form for, if it was that. */
    private function validatedBill(Request $request): ?Bill
    {
        $id = $request->validate([
            'bill_id' => ['nullable', 'integer', Rule::exists('bills', 'id')->where('user_id', CurrentUser::id())->where('direction', BillDirection::Out->value)],
        ])['bill_id'] ?? null;

        return $id === null ? null : Bill::forUser()->findOrFail($id);
    }

    /**
     * What the split editor asks to do with these rows as a paycheck: which
     * saved one they came from, and whether to keep them (the paycheck rule in
     * docs/bills-rules.md). Null when it asks nothing.
     *
     * @param  array<int, array{id: int|null, category_id: int|null, amount: float}>  $rows
     * @param  array<string, mixed>  $transaction
     * @return array{from: Bill|null, save: bool, frequency: BillFrequency|null, second_day: int|null}|null
     */
    private function validatedPaycheck(Request $request, array $rows, array $transaction): ?array
    {
        if (! $request->filled('paycheck_id') && ! $request->boolean('save_paycheck')) {
            return null;
        }

        $new = ! $request->filled('paycheck_id');
        $data = $request->validate([
            'paycheck_id' => ['nullable', 'integer', Rule::exists('bills', 'id')->where('user_id', CurrentUser::id())->where('direction', BillDirection::In->value)],
            'save_paycheck' => ['sometimes', 'boolean'],
            'paycheck_frequency' => [$new ? 'required' : 'exclude', Rule::enum(BillFrequency::class)],
            'paycheck_second_day' => $new
                ? BillController::secondDayRules('paycheck_frequency', (string) $request->input('date'))
                : ['exclude'],
        ], [
            'paycheck_second_day.required_if' => 'Choose the other payday.',
        ], ['paycheck_frequency' => 'how often it comes']);

        // A paycheck's lines come to its deposit, or the next one filled from it
        // would start wrong.
        if ((float) $transaction['amount'] <= 0
            || round(array_sum(array_column($rows, 'amount')), 2) !== round((float) $transaction['amount'], 2)) {
            throw ValidationException::withMessages(['splits' => 'A paycheck has to be a deposit whose lines add up to it.']);
        }

        return [
            'from' => $new ? null : Bill::forUser()->findOrFail($data['paycheck_id']),
            'save' => $request->boolean('save_paycheck'),
            'frequency' => $new ? BillFrequency::from($data['paycheck_frequency']) : null,
            'second_day' => isset($data['paycheck_second_day']) ? (int) $data['paycheck_second_day'] : null,
        ];
    }

    /** @param  array{from: Bill|null, save: bool, frequency: BillFrequency|null, second_day: int|null}|null  $choice */
    private function recordPaycheck(Transaction $deposit, array $rows, ?array $choice): void
    {
        if ($choice === null) {
            return;
        }

        $paycheck = $choice['from'];
        if ($paycheck === null) {
            $paycheck = $this->paychecks->create($deposit, $rows, $choice['frequency'], $choice['second_day']);
        } elseif ($choice['save']) {
            $this->paychecks->replace($paycheck, $deposit, $rows);
        }

        $this->paychecks->markReceived($paycheck, $deposit);
    }

    private function authorizeTransaction(Transaction $transaction): void
    {
        abort_unless($transaction->user_id === CurrentUser::id(), 404);
    }
}
