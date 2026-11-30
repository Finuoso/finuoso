<?php

namespace App\Support;

use App\Models\Account;
use App\Models\Category;
use App\Models\Transaction;
use App\Models\TransactionSplit;
use Illuminate\Contracts\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

/**
 * A bounded search of the signed-in user's ledger, for the MCP
 * `find_transactions` tool: "what was that $84 charge", "what did I spend at
 * Costco in March". Only rows answer those, which is why ROADMAP's "LLM access"
 * allows this one lookup beside tools that otherwise hand over engines.
 *
 * Bounded three ways, each a rule rather than a default:
 * - **A capped page with its total.** At most MAX_LIMIT rows, newest first, and
 *   `matching` says how many there were, so the model can see it was handed a
 *   slice rather than the lot. There is no offset: a question that needs every
 *   row is a question for an aggregate.
 * - **The ledger page's own filter.** The date range and the payee-or-memo text
 *   go through LedgerFilter, the seed the page, the export, bulk edit and the
 *   phone's listing share, so "what the assistant found" and "what the page
 *   shows for that filter" are one sentence. Account, amount and direction are
 *   added around it, since the page answers those with its switcher and columns.
 * - **Only visible accounts.** Account::visible() matches nothing while the user
 *   has Accounts off, the accounts-off rule's reading of the ledger.
 *
 * Names in, names out. The model has no listing of ids to choose from, so
 * accounts and categories are asked for by name (case-insensitive, exact) and
 * rows carry names. A name that matches nothing is refused with the names that
 * would, rather than answered with an empty page that reads as "no such
 * spending". Category names are not unique; a name shared by two categories
 * searches both.
 */
final class TransactionLookup
{
    public const DEFAULT_LIMIT = 20;

    public const MAX_LIMIT = 50;

    /** @return array<string, list<string>> */
    public static function rules(): array
    {
        return [
            'account' => ['nullable', 'string', 'max:120'],
            'category' => ['nullable', 'string', 'max:120'],
            'text' => ['nullable', 'string', 'max:120'],
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:from'],
            'amount_min' => ['nullable', 'numeric', 'min:0'],
            'amount_max' => ['nullable', 'numeric', 'min:0', 'gte:amount_min'],
            'direction' => ['nullable', 'in:in,out'],
            'limit' => ['nullable', 'integer', 'min:1', 'max:'.self::MAX_LIMIT],
        ];
    }

    /**
     * @param  array<string, mixed>  $criteria  validated against rules()
     * @return array{matching: int, returned: int, transactions: list<array<string, mixed>>}
     *
     * @throws UnknownName when an account or category name matches nothing
     */
    public function find(array $criteria): array
    {
        $accounts = Account::visible()->orderBy('name')->get(['id', 'name']);
        $accountIds = $this->accountIds($accounts, $criteria['account'] ?? null);
        $categoryIds = $this->categoryIds($criteria['category'] ?? null);

        $query = (new LedgerFilter(
            from: $criteria['from'] ?? null,
            to: $criteria['to'] ?? null,
            search: ($criteria['text'] ?? '') === '' ? null : $criteria['text'],
        ))->apply(Transaction::forUser()->whereIn('account_id', $accountIds));

        if ($categoryIds !== null) {
            // LedgerFilter's own category clause, once per category of that
            // name, so a split row is found by the category of its line.
            $query->where(function (Builder $q) use ($categoryIds) {
                foreach ($categoryIds as $id) {
                    $q->orWhere(fn (Builder $one) => (new LedgerFilter(category: $id))->apply($one));
                }
            });
        }

        // Compared without sign, on the column rather than abs(amount): PDO binds
        // a float as text, and SQLite compares an expression with no column
        // affinity against text as text, so abs() >= '83.5' matched nothing.
        if (isset($criteria['amount_min'])) {
            $min = (float) $criteria['amount_min'];
            $query->where(fn (Builder $q) => $q->where('amount', '<=', -$min)->orWhere('amount', '>=', $min));
        }
        if (isset($criteria['amount_max'])) {
            $max = (float) $criteria['amount_max'];
            $query->whereBetween('amount', [-$max, $max]);
        }
        match ($criteria['direction'] ?? null) {
            'out' => $query->where('amount', '<', 0),
            'in' => $query->where('amount', '>', 0),
            default => null,
        };

        $matching = (clone $query)->count();
        $limit = (int) ($criteria['limit'] ?? self::DEFAULT_LIMIT);

        $rows = $query->with(['category:id,name', 'splits.category:id,name'])
            ->orderByDesc('date')->orderByDesc('id')
            ->limit($limit)
            ->get();

        $names = $accounts->pluck('name', 'id');

        return [
            'matching' => $matching,
            'returned' => $rows->count(),
            'transactions' => $rows->map(fn (Transaction $t) => $this->row($t, $names))->values()->all(),
        ];
    }

    /**
     * One row restated field by field (the `/api/v1` resource rule). The
     * fingerprint and the provider's id stay out, as TransactionResource
     * leaves them out.
     *
     * @param  Collection<int, string>  $accountNames
     * @return array<string, mixed>
     */
    private function row(Transaction $t, Collection $accountNames): array
    {
        $split = $t->splits->isNotEmpty();

        return [
            'id' => $t->id,
            'date' => $t->date->toDateString(),
            'account' => $accountNames[$t->account_id],
            'amount' => Money::plain($t->amount),
            'payee' => $t->payee,
            'memo' => $t->memo,
            'category' => $split ? null : $t->category?->name,
            'splits' => $t->splits->map(fn (TransactionSplit $s) => [
                'category' => $s->category?->name,
                'amount' => Money::plain($s->amount),
            ])->values()->all(),
            'status' => Str::snake($t->status->name),
            'transfer' => $t->transfer_id !== null,
        ];
    }

    /**
     * @param  Collection<int, Account>  $accounts
     * @return list<int>
     */
    private function accountIds(Collection $accounts, ?string $name): array
    {
        if ($name === null || $name === '') {
            return $accounts->pluck('id')->all();
        }

        $ids = $accounts->filter(fn (Account $a) => mb_strtolower($a->name) === mb_strtolower($name))
            ->pluck('id')->values()->all();

        if ($ids === []) {
            throw new UnknownName('account', $name, $accounts->pluck('name')->all());
        }

        return $ids;
    }

    /** @return list<int>|null  null when no category was asked for */
    private function categoryIds(?string $name): ?array
    {
        if ($name === null || $name === '') {
            return null;
        }

        $categories = Category::forUser()->ordered()->get(['id', 'name']);
        $ids = $categories->filter(fn (Category $c) => mb_strtolower($c->name) === mb_strtolower($name))
            ->pluck('id')->values()->all();

        if ($ids === []) {
            throw new UnknownName('category', $name, $categories->pluck('name')->unique()->values()->all());
        }

        return $ids;
    }
}
