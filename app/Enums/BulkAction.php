<?php

namespace App\Enums;

use App\Support\CurrentUser;
use Illuminate\Contracts\Database\Query\Builder;
use Illuminate\Validation\Rule;

/**
 * What a ledger bulk edit does to the rows it was handed.
 *
 * Modeled on LedgerStatusFilter: a backed enum owning its own copy and its own
 * rules, so TransactionBulkController stays a router and TransactionBulkEditor
 * stays arithmetic.
 *
 * Each case answers three separate questions, and keeping them apart is the
 * point. `rules()` is what the *request* must carry. `skips()` is which of the
 * selected rows cannot take the action and under which name. `verb()` is how
 * the outcome reads back. Adding an action is one case plus one arm of each —
 * no controller change and no new route.
 *
 * The eligibility in `skips()` is expressed as **query scopes, not per-row
 * checks**, and that is load-bearing rather than stylistic: `isSplit()` is
 * `splits()->exists()`, so asking it row by row is one query per row, and a
 * 3,000-row categorize would spend 3,000 round trips deciding what it is
 * allowed to do before writing anything. Every rule here is expressible in SQL,
 * so the skip counts come from two `whereIn` queries whatever the batch size.
 */
enum BulkAction: string
{
    case SetCategory = 'category';
    case SetPayee = 'payee';
    case SetCleared = 'cleared';
    case Delete = 'delete';

    /** The action's own name, as the bulk bar's button says it. */
    public function label(): string
    {
        return match ($this) {
            self::SetCategory => 'Categorize',
            self::SetPayee => 'Rename',
            self::SetCleared => 'Mark',
            self::Delete => 'Delete',
        };
    }

    /** How the outcome sentence opens — see BulkEditResult::message(). */
    public function verb(): string
    {
        return match ($this) {
            self::SetCategory => 'Categorized',
            self::SetPayee => 'Renamed',
            self::SetCleared => 'Marked',
            self::Delete => 'Deleted',
        };
    }

    /**
     * The payload this action needs, validated as a second pass once the action
     * itself is known. Each mirrors the single-row endpoint it generalizes, so a
     * rule can never be stricter one row at a time than fifty at a time:
     * `category_id` is TransactionController::category()'s user-scoped exists,
     * `payee` is validated()'s own, `cleared` is status()'s own.
     *
     * `present` on category_id rather than `required`, because null is a real
     * answer here — "— Uncategorized —" is a choice a reader makes on purpose —
     * while an *absent* key is still a malformed request.
     *
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        return match ($this) {
            self::SetCategory => ['category_id' => [
                'present',
                'nullable',
                Rule::exists('categories', 'id')->where('user_id', CurrentUser::id()),
            ]],
            self::SetPayee => ['payee' => ['required', 'string', 'max:120']],
            self::SetCleared => ['cleared' => ['required', 'boolean']],
            self::Delete => [],
        };
    }

    /**
     * Which selected rows this action cannot touch, keyed by the reason to
     * report them under. Order matters: a row is counted once, under the first
     * reason that claims it, so a split transfer leg is not reported twice.
     *
     * @return array<string, callable(Builder): Builder>
     */
    public function skips(): array
    {
        return match ($this) {
            self::SetCategory => [
                // A transfer's inflow leg carries no category at all —
                // TransferService nulls it on every write and
                // TransactionController::category() 422s a single-row attempt —
                // so there is nothing here to set. The *outflow* leg is the one
                // that legitimately carries the category, and is not skipped.
                BulkSkipReason::Transfer->value => fn (Builder $q) => $q
                    ->whereNotNull('transfer_id')->where('amount', '>=', 0),
                // Once a row is split, its own category_id stops being the
                // operative fact (see Transaction::splits()) — the same reason
                // the ledger replaces the picker with a split-summary link, and
                // the same 422 the single-row endpoint already gives.
                BulkSkipReason::Split->value => fn (Builder $q) => $q->whereHas('splits'),
            ],
            self::SetPayee => [
                // Both legs of a transfer derive their payee from the peer
                // account's name, and TransferService rewrites it on every
                // save — so a rename here is not rejected so much as *undone*
                // by the next edit of that transfer. Silently accepting it
                // would be the worst of the three outcomes.
                BulkSkipReason::Transfer->value => fn (Builder $q) => $q->whereNotNull('transfer_id'),
            ],
            // Clearing is a fact about a row whatever kind it is, and a delete
            // that refused transfers would be unable to undo a bad import.
            self::SetCleared, self::Delete => [],
        };
    }
}
