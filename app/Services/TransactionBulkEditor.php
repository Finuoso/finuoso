<?php

namespace App\Services;

use App\BankSync\OpeningBalance;
use App\Enums\BulkAction;
use App\Enums\TransactionStatus;
use App\Models\Account;
use App\Models\Category;
use App\Models\Transaction;
use App\Support\BulkEditResult;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Applies one BulkAction to a resolved set of transaction ids.
 *
 * The controller decides *which* rows (see TransactionBulkController::select()),
 * this decides what happens to them. It is handed ids rather than a builder on
 * purpose: the two selection modes — a ticked list and "everything matching the
 * filter" — converge on a plain id list the moment they are read, so nothing
 * downstream can accidentally mutate a query still carrying a `whereHas`, and
 * both modes are provably the same code path from here on.
 *
 * ## Three of the four actions are a single query, and that is deliberate
 *
 * The instinct is to loop over the selection and `save()` each row. For one
 * action that is required and for three it is waste. `Transaction::booted()`
 * recomputes `fingerprint` in a `saving()` hook, and its inputs are exactly
 * `date`, `amount` and `payee` — so a query-builder `update()` of `category_id`
 * or `status` skips a hook that had nothing to recompute anyway, while a rename
 * *must* go through the model, because only the hook knows which rows follow
 * the edit: a manual row's fingerprint is rehashed against its new payee, and
 * an imported row's stays frozen on what the bank sent (the dedupe rule in
 * docs/csv-import-rules.md). A bare UPDATE would get the manual half wrong.
 *
 * So: category and cleared are one UPDATE each, delete is two statements, and
 * rename is the one loop. A 3,000-row recategorize is a single query. Do not
 * "make these consistent" by turning the fast three into loops — the
 * inconsistency *is* the rule, and the fingerprint is why.
 */
final class TransactionBulkEditor
{
    public function __construct(private readonly TransferService $transfers) {}

    /**
     * @param  Collection<int, int>  $ids  already scoped to $account by the caller
     * @param  array<string, mixed>  $payload  validated against $action->rules()
     */
    public function apply(Account $account, Collection $ids, BulkAction $action, array $payload): BulkEditResult
    {
        return DB::transaction(function () use ($account, $ids, $action, $payload) {
            [$eligible, $skipped] = $this->partition($account, $ids, $action);

            $note = null;

            $applied = match ($action) {
                BulkAction::SetCategory => $this->setCategory($account, $eligible, $payload['category_id'] ?? null),
                BulkAction::SetPayee => $this->setPayee($account, $eligible, (string) $payload['payee']),
                BulkAction::SetCleared => $this->setCleared($account, $eligible, (bool) $payload['cleared']),
                BulkAction::Delete => $this->delete($account, $eligible, $note),
            };

            return new BulkEditResult($action, $applied, $skipped, $note);
        });
    }

    /**
     * Split the selection into what the action can touch and what it cannot,
     * counting each skipped row exactly once under the first reason that claims
     * it. Two queries at most, whatever the batch size — see BulkAction::skips()
     * for why the eligibility is SQL rather than a per-row check.
     *
     * @param  Collection<int, int>  $ids
     * @return array{Collection<int, int>, array<string, int>}
     */
    private function partition(Account $account, Collection $ids, BulkAction $action): array
    {
        $remaining = $ids->values();
        $skipped = [];

        foreach ($action->skips() as $reason => $scope) {
            if ($remaining->isEmpty()) {
                break;
            }

            $hit = $scope($this->rows($account, $remaining))->pluck('id');

            if ($hit->isNotEmpty()) {
                $skipped[$reason] = $hit->count();
                $remaining = $remaining->diff($hit)->values();
            }
        }

        return [$remaining, $skipped];
    }

    /**
     * @param  Collection<int, int>  $ids
     */
    private function setCategory(Account $account, Collection $ids, ?int $categoryId): int
    {
        if ($ids->isEmpty()) {
            return 0;
        }

        // A transfer goes one at a time through TransferService, which decides
        // the side its category sits on; nothing else needs a model.
        $category = $categoryId === null ? null : Category::forUser()->findOrFail($categoryId);
        $this->rows($account, $ids)->whereNotNull('transfer_id')->with(['account', 'transferPeer.account'])->get()
            ->each(fn (Transaction $leg) => $this->transfers->categorize($leg, $category));

        $this->rows($account, $ids)->whereNull('transfer_id')->update(['category_id' => $categoryId]);

        // The count is the rows we decided to write, not `update()`'s return.
        // MySQL reports *changed* rows and SQLite reports *matched* ones, so
        // setting a category fifty rows already carry answers 0 on one driver
        // and 50 on the other — and CI runs both. What the reader asked for and
        // what happened agree either way; the driver's opinion of "changed"
        // does not belong in the sentence.
        return $ids->count();
    }

    /**
     * The one action that cannot be a single UPDATE: `payee` is a fingerprint
     * input, so every manual row needs its own hash, and the hash is decided
     * in a model `saving()` hook that a query-builder update never fires —
     * the same hook that leaves an imported row's fingerprint alone.
     *
     * `lazyById(500)` keeps a large batch off the heap. Chunking on id while
     * writing is safe here in a way it is not for the export (which chunks with
     * `lazy()` because it orders by date): ids do not move, and nothing in this
     * loop changes the set being walked.
     *
     * @param  Collection<int, int>  $ids
     */
    private function setPayee(Account $account, Collection $ids, string $payee): int
    {
        if ($ids->isEmpty()) {
            return 0;
        }

        $applied = 0;

        $this->rows($account, $ids)->lazyById(500)->each(function (Transaction $transaction) use ($payee, &$applied) {
            $transaction->payee = $payee;
            $transaction->save();
            $applied++;
        });

        return $applied;
    }

    /**
     * @param  Collection<int, int>  $ids
     */
    private function setCleared(Account $account, Collection $ids, bool $cleared): int
    {
        if ($ids->isEmpty()) {
            return 0;
        }

        // ->value because a query-builder update bypasses the model's casts.
        // Uncleared, not Pending: this mirrors TransactionController::status()
        // exactly, so the row-at-a-time checkbox and the batch cannot disagree.
        $this->rows($account, $ids)->update([
            'status' => ($cleared ? TransactionStatus::Cleared : TransactionStatus::Uncleared)->value,
        ]);

        return $ids->count();
    }

    /**
     * Delete partitions rather than loops: transfer legs go one at a time
     * through TransferService (which decides whether the other side goes too),
     * everything else goes in one statement. That skips Transaction's `deleting` hook, so the one
     * thing the hook does (the opening-balance rule) is asked for here, once for
     * the whole batch. `transaction_splits` cascades at the database level, so a
     * split row's allocations go with it untouched.
     *
     * The `$seen` map is the whole point. `transfer_id` is `nullOnDelete` and
     * TransferService::delete() takes out the peer, so a selection holding
     * *both* legs of one transfer would come back here for a row that is
     * already gone. Marking the peer seen before deleting is what makes
     * "select everything and delete it" safe.
     *
     * @param  Collection<int, int>  $ids
     */
    private function delete(Account $account, Collection $ids, ?string &$note): int
    {
        if ($ids->isEmpty()) {
            return 0;
        }

        $legs = $this->rows($account, $ids)->whereNotNull('transfer_id')->get();

        $seen = [];
        $peersOutsideSelection = 0;

        foreach ($legs as $leg) {
            if (isset($seen[$leg->id])) {
                continue;
            }

            $peerId = $leg->transfer_id;
            $seen[$leg->id] = true;
            $seen[$peerId] = true;

            // A peer the reader did not select is a row disappearing from a
            // ledger they are not looking at. Counted so the sentence can say
            // so. A peer that is kept is an ordinary row now, so one that was
            // selected goes with the rest below.
            if ($this->transfers->delete($leg) && ! $ids->contains($peerId)) {
                $peersOutsideSelection++;
            }
        }

        // Whatever is left is an ordinary row (or an orphaned leg whose peer was
        // deleted long ago, which the FK already nulled). Anything the loop above
        // removed no longer matches.
        $rest = $this->rows($account, $ids)->whereNull('transfer_id');
        OpeningBalance::release((int) $account->id, clone $rest);
        $rest->delete();

        if ($peersOutsideSelection > 0) {
            $note = $peersOutsideSelection.' '.Str::plural('transfer', $peersOutsideSelection)
                .' also removed the matching entry in the other account';
        }

        return $ids->count();
    }

    /**
     * Every query in this class goes through here. Scoping to the account *and*
     * the user on each statement is belt and braces — the ids were resolved from
     * an account-scoped query already — but it costs one `where` and it means no
     * future method can reach outside this ledger by forgetting to.
     *
     * @param  Collection<int, int>  $ids
     */
    private function rows(Account $account, Collection $ids): Builder
    {
        return Transaction::query()
            ->forUser()
            ->where('account_id', $account->id)
            ->whereIn('id', $ids);
    }
}
