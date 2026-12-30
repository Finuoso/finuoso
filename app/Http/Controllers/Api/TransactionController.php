<?php

namespace App\Http\Controllers\Api;

use App\Enums\TransactionSource;
use App\Exceptions\CodedHttpException;
use App\Http\Controllers\Controller;
use App\Http\Resources\TransactionResource;
use App\Models\Account;
use App\Models\Transaction;
use App\Services\TransactionSplitWriter;
use App\Support\CurrentUser;
use App\Support\LedgerFilter;
use App\Support\PlainTransactionInput;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * One account's ledger for the phone, quick capture into it, and correcting or
 * deleting a row.
 *
 * The listing is LedgerFilter — the ledger page's and the export's own seed —
 * so "what the phone shows for these filters" and "what the page shows" are
 * one sentence. That includes `review=1`, the **bank-sync review queue**:
 * synced rows nobody has categorized yet (Transaction::scopeNeedsCategory).
 * It was a parameter of this listing alone until the ledger page gained a
 * control for it (2026-11-14); it is now LedgerFilter's sixth field, spelled
 * the same, so the phone's queue and the page's are one query.
 *
 * Cursor-paginated rather than paged: a ledger grows at the top while it is
 * being read, which shifts a page number's rows under the reader.
 *
 * The inline category, memo and status writes are not here — /api/v1 routes
 * those to the web TransactionController's own methods, which already answer
 * JSON and authorize through CurrentUser, so there is one implementation of
 * each. The edit and the delete are here because the web's answer a page: they
 * share its validation (PlainTransactionInput) and its split rule
 * (TransactionSplitWriter).
 */
class TransactionController extends Controller
{
    public function index(Request $request, Account $account): AnonymousResourceCollection
    {
        $filter = LedgerFilter::fromRequest($request);
        $query = $filter->apply($account->transactions()->with(['splits', 'transferPeer']));

        return TransactionResource::collection(
            $query->orderByDesc('date')->orderByDesc('id')->cursorPaginate(50)->withQueryString()
        );
    }

    /**
     * Every open account's rows in one listing, so the review queue is one
     * request rather than one per account. The same filters less `search`: a
     * new endpoint takes no payee in its URL (the suggestion rule in
     * docs/api-rules.md), and refusing it says so where ignoring it would
     * answer a search with everything.
     */
    public function all(Request $request): AnonymousResourceCollection
    {
        $request->validate(['search' => ['prohibited']]);
        $filter = LedgerFilter::fromRequest($request);
        $query = $filter->apply(Transaction::query()->forUser()->with(['splits', 'transferPeer'])
            ->whereIn('account_id', Account::visible()->where('active', true)->select('id')));

        return TransactionResource::collection(
            $query->orderByDesc('date')->orderByDesc('id')->cursorPaginate(50)->withQueryString()
        );
    }

    /** One row as it stands: what a client re-reads after a write it is unsure of. */
    public function show(Transaction $transaction): JsonResponse
    {
        return (new TransactionResource($transaction->load(['splits', 'transferPeer'])))->response();
    }

    /**
     * A plain transaction: no transfer, no split. Those stay on the web form.
     *
     * **Safe to retry with an `Idempotency-Key`.** A phone on a bad connection
     * cannot tell a lost request from a lost answer, and a manual row is never
     * deduplicated (its fingerprint only matters to an import), so a blind
     * retry used to be a second transaction. With the header, the first answer
     * is remembered for `finuoso.api.idempotency_minutes`: the same key and the
     * same body answer 200 with the row already made; the same key with a
     * different body is refused (`idempotency_mismatch`), since that is a
     * client bug rather than a retry. Without the header nothing changes.
     *
     * Remembered in the cache rather than a table: the window is short, and
     * losing the cache only degrades to the behaviour without the header. The
     * lock makes two copies of one request arriving together a single write.
     */
    public function store(Request $request, Account $account): JsonResponse
    {
        $key = $request->header('Idempotency-Key');

        if ($key === null) {
            return $this->create($request, $account);
        }

        if (! preg_match('/^[\x21-\x7E]{1,255}$/', $key)) {
            throw new CodedHttpException(422, 'invalid_idempotency_key', 'The Idempotency-Key header must be 1 to 255 printable characters.');
        }

        $slot = 'api-idempotency:'.CurrentUser::id().':'.hash('sha256', $key);
        $body = $this->bodyHash($request, $account);

        try {
            return Cache::lock($slot.':lock', 10)->block(5, function () use ($request, $account, $slot, $body): JsonResponse {
                $seen = Cache::get($slot);

                if ($seen !== null) {
                    if ($seen['body'] !== $body) {
                        throw new CodedHttpException(422, 'idempotency_mismatch', 'This Idempotency-Key was already used for a different transaction.');
                    }

                    // Gone since (deleted on the web): treat the key as unused
                    // rather than answer with a row that no longer exists.
                    if ($made = $account->transactions()->with('splits')->find($seen['id'])) {
                        return (new TransactionResource($made))->response()->header('Idempotent-Replayed', 'true');
                    }
                }

                $response = $this->create($request, $account);
                Cache::put($slot, ['id' => $response->getData(true)['data']['id'], 'body' => $body],
                    now()->addMinutes((int) config('finuoso.api.idempotency_minutes')));

                return $response;
            });
        } catch (LockTimeoutException) {
            throw new CodedHttpException(409, 'request_in_progress', 'The same request is still being handled. Try again in a moment.');
        }
    }

    /**
     * Change a transaction's own facts: date, payee, memo, amount and category,
     * by the ledger form's rules. A memo or category left out of the request is
     * left alone. A split row keeps its categories, which live on its split
     * rows, and its amount cannot drop below what they allocate.
     */
    public function update(Request $request, Transaction $transaction, TransactionSplitWriter $splits): JsonResponse
    {
        $this->refuseTransfer($transaction);
        $validated = PlainTransactionInput::validated($request);

        if ($transaction->isSplit()) {
            unset($validated['category_id']);
            $splits->refuseAmountBelowSplits($transaction, (float) $validated['amount']);
        } elseif (! $request->exists('category_id')) {
            unset($validated['category_id']);
        }

        DB::transaction(fn () => $transaction->update($validated));

        return (new TransactionResource($transaction->refresh()->load('splits')))->response();
    }

    /** Delete a transaction. A synced one stays deleted: the next sync does not write it again. */
    public function destroy(Transaction $transaction): JsonResponse
    {
        $this->refuseTransfer($transaction);
        DB::transaction(fn () => $transaction->delete());

        return response()->json(['data' => ['deleted' => true]]);
    }

    /**
     * A transfer is two rows in two ledgers, and changing one from a list that
     * shows only its own side would move the other unseen. Those stay on the web.
     */
    private function refuseTransfer(Transaction $transaction): void
    {
        if ($transaction->isTransfer()) {
            throw new CodedHttpException(422, 'transaction_not_editable', 'A transfer is changed or deleted in Finuoso on the web.');
        }
    }

    private function create(Request $request, Account $account): JsonResponse
    {
        $transaction = $account->transactions()->create(
            PlainTransactionInput::validated($request) + ['source' => TransactionSource::Manual]
        );

        // refresh(): `status` is the column's default, which create() does not read back.
        return (new TransactionResource($transaction->refresh()->load('splits')))->response()->setStatusCode(201);
    }

    /** What the request asked for, as sent — before validation normalizes the amount. */
    private function bodyHash(Request $request, Account $account): string
    {
        $fields = collect($request->only(['date', 'payee', 'memo', 'amount', 'direction', 'category_id']))
            ->map(fn ($value) => $value === null ? null : (string) $value)
            ->sortKeys()
            ->all();

        return hash('sha256', $account->id.'|'.json_encode($fields));
    }
}
