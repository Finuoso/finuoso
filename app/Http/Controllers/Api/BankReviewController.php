<?php

namespace App\Http\Controllers\Api;

use App\BankSync\HeldReview;
use App\Enums\RemoteTransactionState;
use App\Exceptions\CodedHttpException;
use App\Http\Controllers\Controller;
use App\Http\Resources\HeldTransactionResource;
use App\Http\Resources\TransactionResource;
use App\Models\RemoteTransaction;
use App\Models\Transaction;
use App\Support\CurrentUser;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * The bank review page for the phone: the rows a sync held back, and the
 * answers to them. Every decision is App\BankSync\HeldReview's, as on the web;
 * this lists them flat, by account id, and says in a code when a row was
 * already answered. The bank-review rule in docs/api-rules.md.
 */
class BankReviewController extends Controller
{
    /** The state each answer starts from, so a refusal can say whether that was the reason. */
    private const FROM = [
        'same' => RemoteTransactionState::Held,
        'add' => RemoteTransactionState::Held,
        'dismiss' => RemoteTransactionState::Held,
        'restore' => RemoteTransactionState::Dismissed,
        'unpair' => RemoteTransactionState::Written,
    ];

    public function __construct(private HeldReview $review) {}

    public function index(): JsonResponse
    {
        abort_unless(config('finuoso.bank_sync.enabled'), 404);
        $userId = CurrentUser::id();

        $held = [];
        foreach ($this->review->groups($userId) as $group) {
            foreach ($group['rows'] as $row) {
                $held[] = (new HeldTransactionResource($row['held']))->in($group['account'])->toArray(request()) + [
                    'match' => $this->row($row['match']),
                    'resembles' => $this->row($row['resembles']),
                ];
            }
        }

        $dismissed = [];
        foreach ($this->review->dismissed($userId) as $group) {
            foreach ($group['rows'] as $row) {
                $dismissed[] = (new HeldTransactionResource($row))->in($group['account'])->toArray(request());
            }
        }

        $paired = [];
        foreach ($this->review->paired($userId) as $group) {
            foreach ($group['rows'] as $row) {
                $paired[] = (new HeldTransactionResource($row))->in($group['account'])->toArray(request()) + [
                    'transaction' => $this->row($row->transaction),
                ];
            }
        }

        return response()->json(['data' => [
            'held' => $held,
            'dismissed' => $dismissed,
            'paired' => $paired,
            'unreachable' => $this->review->unreachable($userId),
        ]]);
    }

    public function decide(Request $request, RemoteTransaction $remoteTransaction): JsonResponse
    {
        abort_unless(config('finuoso.bank_sync.enabled'), 404);
        $data = $request->validate([
            'action' => ['required', Rule::in(array_keys(self::FROM))],
            'transaction_id' => ['required_if:action,same', 'nullable', 'integer',
                Rule::exists('transactions', 'id')->where('user_id', CurrentUser::id())],
        ]);

        try {
            match ($data['action']) {
                'same' => $this->review->same($remoteTransaction, Transaction::query()->forUser()->findOrFail($data['transaction_id'])),
                'add' => $this->review->add($remoteTransaction),
                'dismiss' => $this->review->dismiss($remoteTransaction),
                'restore' => $this->review->restore($remoteTransaction),
                'unpair' => $this->review->unpair($remoteTransaction),
            };
        } catch (ValidationException $e) {
            // Refused because the row has moved on (a retry whose first answer
            // was lost, or an answer given on the web), or for the answer itself?
            // A phone re-reads the list for the first and tells the user the second.
            throw $remoteTransaction->fresh()?->state === self::FROM[$data['action']]
                ? $e
                : new CodedHttpException(422, 'already_answered', $e->getMessage());
        }

        $remoteTransaction->refresh();

        return response()->json(['data' => [
            'id' => $remoteTransaction->id,
            'state' => $remoteTransaction->state->value,
            'transaction' => $remoteTransaction->state === RemoteTransactionState::Written
                ? $this->row($remoteTransaction->transaction)
                : null,
        ]]);
    }

    /** @return array<string, mixed>|null */
    private function row(?Transaction $transaction): ?array
    {
        return $transaction === null ? null : (new TransactionResource($transaction))->toArray(request());
    }
}
