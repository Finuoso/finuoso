<?php

namespace App\Models;

use App\BankSync\OpeningBalance;
use App\Bills\BillMatcher;
use App\Enums\TransactionSource;
use App\Enums\TransactionStatus;
use App\Models\Concerns\BelongsToUser;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Number;

class Transaction extends Model
{
    use BelongsToUser, HasFactory;

    protected $fillable = [
        'account_id', 'category_id', 'transfer_id', 'date', 'payee', 'memo',
        'amount', 'status', 'source', 'external_id', 'fingerprint', 'imported_at',
    ];

    protected function casts(): array
    {
        return [
            'date' => 'date',
            'amount' => 'decimal:2',
            'status' => TransactionStatus::class,
            'source' => TransactionSource::class,
            'imported_at' => 'datetime',
            'in_opening' => 'boolean',
        ];
    }

    protected static function booted(): void
    {
        static::saving(fn (Transaction $transaction) => $transaction->settleFingerprint());

        // The opening-balance rule (docs/bank-sync-rules.md): a row taken out of
        // its ledger's starting balance settles with it when it changes or goes.
        // A query-builder update or delete fires neither, so one that touches a
        // row's amount, date or existence asks OpeningBalance itself.
        static::updating(function (Transaction $transaction): void {
            if ($transaction->isDirty(['account_id', 'date', 'amount'])) {
                OpeningBalance::settle($transaction);
            }
        });
        // The matching rule (docs/bills-rules.md): a payment marks its bill's due
        // date paid, whoever wrote it.
        static::saved(function (Transaction $transaction): void {
            if ($transaction->wasRecentlyCreated || $transaction->wasChanged(['date', 'payee', 'amount'])) {
                app(BillMatcher::class)->transactionSaved($transaction);
            }
        });
        static::deleting(fn (Transaction $transaction) => OpeningBalance::release(
            (int) $transaction->account_id,
            static::query()->whereKey($transaction->id),
        ));
    }

    /**
     * What the saving hook does, public so a writer that inserts in bulk (the
     * data restore) applies the same rule rather than a copy of it.
     *
     * An imported or synced row's fingerprint is frozen at insert: it names the
     * record the bank sent, and the bank keeps sending that record however the
     * row is renamed or corrected here. See the dedupe rule in
     * docs/csv-import-rules.md.
     */
    public function settleFingerprint(): void
    {
        $tracksEdits = ! $this->isStatedBySource();

        if ($this->fingerprint === null
            || ($tracksEdits && $this->isDirty(['date', 'amount', 'payee']))) {
            $this->fingerprint = static::fingerprintFor(
                $this->date->toDateString(),
                (float) $this->amount,
                $this->payee,
            );
        }
    }

    /**
     * Dedupe key shared by manual entries, CSV imports, and (later) bank sync:
     * same-day, same-amount, same-normalized-payee rows collide on purpose so
     * imports can flag them; the column is non-unique because legitimate
     * duplicates exist (two identical coffees) and the user decides.
     *
     * It identifies the *source's* record: for a manual row that is the row as
     * it stands, for an imported row it is the row as the file stated it —
     * which is why the saving hook above stops recomputing it after import.
     */
    public static function fingerprintFor(string $date, float $amount, string $payee): string
    {
        $normalizedPayee = mb_strtolower(trim(preg_replace('/\s+/', ' ', $payee)));

        return hash('sha256', $date.'|'.number_format($amount, 2, '.', '').'|'.$normalizedPayee);
    }

    public function account(): BelongsTo
    {
        return $this->belongsTo(Account::class);
    }

    public function category(): BelongsTo
    {
        return $this->belongsTo(Category::class);
    }

    public function transferPeer(): BelongsTo
    {
        return $this->belongsTo(self::class, 'transfer_id');
    }

    public function isTransfer(): bool
    {
        return $this->transfer_id !== null;
    }

    /** Whether a bank feed or a file wrote this row, rather than a person. */
    private function isStatedBySource(): bool
    {
        return in_array($this->source, [TransactionSource::Import, TransactionSource::Sync], true);
    }

    /**
     * Whether this row is a bank's or a file's own record of the money: one it
     * wrote, or a hand-entered one a held bank row was matched to (HeldReview::
     * same() gives that row the bank's id and leaves its source alone).
     */
    public function isBankRecord(): bool
    {
        return $this->isStatedBySource() || $this->external_id !== null;
    }

    /**
     * "Transfer to Savings", from the other side's account as it is named now.
     * The payee may say something else entirely. Null when not a transfer.
     */
    public function transferLabel(): ?string
    {
        $other = $this->transferPeer?->account?->name;

        return $other === null ? null : 'Transfer '.((float) $this->amount < 0 ? 'to ' : 'from ').$other;
    }

    /**
     * A transaction's amount is a fixed bank fact, so unlike BudgetItem there
     * is no rollup here — splits allocate into the stored amount, never
     * redefine it. The stored category_id is left untouched by splitting: its
     * presence/absence is only meaningful once isSplit() is false again.
     */
    public function splits(): HasMany
    {
        return $this->hasMany(TransactionSplit::class)->orderBy('sort_order')->orderBy('id');
    }

    /**
     * The bank-sync review queue: rows a feed wrote that nobody has given a
     * category yet. A split carries its categories on its rows and a transfer
     * needs none, so neither is waiting on anyone. A query scope rather than a per-row check, the bulk-edit rule's
     * reason — isSplit() is a query of its own.
     */
    public function scopeNeedsCategory(Builder $query): Builder
    {
        return $query->where('source', TransactionSource::Sync)->awaitingCategory();
    }

    /**
     * needsCategory() without the source: any row that could be given a
     * category and has none, imported and hand-entered alike. What the
     * ledger's on-demand category review scans (the suggestion-review rule's
     * manual run in docs/bank-sync-rules.md), and the guard its writes re-check
     * so a row filed by hand since the review was drawn keeps its category.
     */
    public function scopeAwaitingCategory(Builder $query): Builder
    {
        return $query->whereNull('category_id')
            ->whereNull('transfer_id')
            ->whereDoesntHave('splits');
    }

    public function isSplit(): bool
    {
        return $this->splits()->exists();
    }

    /**
     * What the split rows have allocated out of this transaction's amount.
     *
     * The ceiling — allocated never exceeds abs(amount) — is enforced by
     * TransactionController from two sides: a posted split set is judged
     * against the amount posted beside it, and a post that leaves the split
     * alone may not edit the amount down below what is already allocated. Only
     * the second reads this; the first sums the rows it was sent.
     */
    public function allocatedSplitTotal(): float
    {
        return round((float) $this->splits()->sum('amount'), 2);
    }

    /**
     * The one-line description of a split's contents — "Groceries $50.00, Gas
     * $20.00" — shared by the ledger row's .split-summary link and the Edit
     * button's dataset, which is what the transaction modal reads to show a
     * split row's categories instead of the dormant category_id select. The
     * JS in ledger/index.blade.php builds the same sentence for a row it
     * repaints without a reload and stays hand-synced with this.
     */
    public function splitSummarySentence(): string
    {
        return $this->splits
            ->map(fn (TransactionSplit $split) => ($split->category->name ?? 'Uncategorized')
                .' '.Number::currency((float) $split->amount))
            ->join(', ');
    }
}
