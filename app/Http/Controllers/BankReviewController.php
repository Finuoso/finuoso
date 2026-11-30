<?php

namespace App\Http\Controllers;

use App\BankSync\HeldReview;
use App\Models\Account;
use App\Models\RemoteTransaction;
use App\Models\Transaction;
use App\Support\CurrentUser;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

/**
 * The review page for bank rows a dedupe tier held back: each beside the
 * ledger row it resembles, with the three answers HeldReview gives. This
 * validates, calls and words the outcome; every decision is HeldReview's. A
 * Dismiss can be taken back from the page's Dismissed list, and a pairing from
 * its Paired list. See
 * the held-review rule in docs/bank-sync-rules.md.
 *
 * Inside the accounts-enabled group and 404s while bank sync is off, like the
 * rest of the feature's endpoints.
 */
class BankReviewController extends Controller
{
    public function __construct(private HeldReview $review) {}

    public function index(): View
    {
        $this->ensureEnabled();
        $userId = CurrentUser::id();

        return view('bank-review.index', [
            'groups' => $this->review->groups($userId),
            'unreachable' => $this->review->unreachable($userId),
            'dismissed' => $this->review->dismissed($userId),
            'paired' => $this->review->paired($userId),
        ]);
    }

    public function decide(Request $request, RemoteTransaction $remoteTransaction): RedirectResponse
    {
        $this->ensureEnabled();
        abort_unless((int) $remoteTransaction->user_id === CurrentUser::id(), 404);
        $data = $request->validate([
            'action' => ['required', Rule::in(['same', 'add', 'dismiss', 'restore', 'unpair'])],
            'transaction_id' => ['required_if:action,same', 'nullable', 'integer'],
        ]);

        $message = match ($data['action']) {
            'same' => $this->same($remoteTransaction, (int) $data['transaction_id']),
            'add' => $this->add($remoteTransaction),
            'dismiss' => $this->dismiss($remoteTransaction),
            'restore' => $this->restore($remoteTransaction),
            'unpair' => $this->unpair($remoteTransaction),
        };

        return redirect()->route('bank-review.index')->with('status', $message);
    }

    /** One answer for every held row on one ledger: a first sync over imported history can hold dozens. */
    public function bulk(Request $request): RedirectResponse
    {
        $this->ensureEnabled();
        $data = $request->validate([
            'account_id' => ['required', 'integer'],
            'action' => ['required', Rule::in(['add', 'dismiss', 'restore'])],
        ]);
        $account = Account::query()->forUser()->findOrFail($data['account_id']);

        if ($data['action'] === 'add') {
            $count = $this->review->addAll($account);
            $message = trans_choice('Added :count transaction to|Added :count transactions to', $count)." {$account->name}.";
        } elseif ($data['action'] === 'restore') {
            $count = $this->review->restoreAll($account);
            $message = trans_choice('Restored :count transaction for|Restored :count transactions for', $count)." {$account->name}. Say what each one is below.";
        } else {
            $count = $this->review->dismissAll($account);
            $message = trans_choice('Dismissed :count transaction held for|Dismissed :count transactions held for', $count)." {$account->name}. They are listed under Dismissed below, where they can be restored.";
        }

        return redirect()->route('bank-review.index')->with('status', $message);
    }

    private function same(RemoteTransaction $held, int $transactionId): string
    {
        // forUser, so another user's id matches nothing rather than reaching across.
        $existing = Transaction::query()->forUser()->findOrFail($transactionId);
        $this->review->same($held, $existing);

        return "Paired with {$existing->payee}. Nothing was added. It is listed under Paired below, where it can be undone.";
    }

    private function add(RemoteTransaction $held): string
    {
        $this->review->add($held);

        return "Added {$held->payee} to the ledger.";
    }

    private function dismiss(RemoteTransaction $held): string
    {
        $this->review->dismiss($held);

        return "Dismissed {$held->payee}. It will not be written. It is listed under Dismissed below, where it can be restored.";
    }

    private function restore(RemoteTransaction $dismissed): string
    {
        $this->review->restore($dismissed);

        return "Restored {$dismissed->payee}. Say what it is below.";
    }

    private function unpair(RemoteTransaction $written): string
    {
        $this->review->unpair($written);

        return "Unpaired {$written->payee}. Say what it is below.";
    }

    private function ensureEnabled(): void
    {
        abort_unless(config('finuoso.bank_sync.enabled'), 404);
    }
}
