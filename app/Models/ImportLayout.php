<?php

namespace App\Models;

use App\Models\Concerns\BelongsToUser;
use App\Support\ImportLayoutSignature;
use App\Support\RememberedLayout;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One remembered ledger-import column layout: "in a file with this header row,
 * landing in this account, these columns mean these fields". The shape half of
 * import memory — see the remembered-layout rule in docs/csv-import-rules.md,
 * and the migration for why the key is (account, signature) rather than either
 * one alone.
 */
class ImportLayout extends Model
{
    use BelongsToUser;

    protected $fillable = ['account_id', 'signature', 'headers', 'mapping'];

    protected function casts(): array
    {
        return [
            'headers' => 'array',
            'mapping' => 'array',
        ];
    }

    public function account(): BelongsTo
    {
        return $this->belongsTo(Account::class);
    }

    /**
     * The layout to arrive on the preview with, or null to fall back to
     * CsvImportService::guessMapping().
     *
     * Two tiers, and the gap between them is the point. This account's own
     * saved layout for this header row is applied outright. Failing that, the
     * *same header row* under another of the user's accounts is offered as a
     * guess — which is what stops a second account at the same bank costing a
     * second mapping session, without pretending the two files are known to be
     * the same file.
     *
     * A disagreement among those other accounts returns nothing at all rather
     * than picking a winner: two accounts that read one header row differently
     * are evidence the row is ambiguous, which is precisely when a confident
     * preselection would be worst. CategoryMatcher::suggest() refuses a tie for
     * the same reason. Note that several accounts agreeing is *not* a tie —
     * that is one answer arrived at more than once — so the grouping is by
     * mapping, not by row count.
     *
     * @param  list<string>  $headers
     */
    public static function resolve(Account $account, array $headers): ?RememberedLayout
    {
        $signature = ImportLayoutSignature::of($headers);

        $own = static::forUser()
            ->where('account_id', $account->id)
            ->where('signature', $signature)
            ->first();

        if ($own !== null) {
            return new RememberedLayout($own->mapping);
        }

        $others = static::forUser()
            ->where('signature', $signature)
            ->where('account_id', '!=', $account->id)
            ->with('account')
            ->latest('updated_at')
            ->get();

        if ($others->isEmpty()) {
            return null;
        }

        $distinct = $others->groupBy(fn (self $layout) => static::mappingKey($layout->mapping));
        if ($distinct->count() > 1) {
            return null;
        }

        $borrowed = $others->first();

        // An account deleted mid-flight cascades its layouts away, so a null
        // account here is not reachable — but the banner names the account, and
        // a borrow it cannot name is not one worth offering.
        return $borrowed->account === null
            ? null
            : new RememberedLayout($borrowed->mapping, $borrowed->account);
    }

    /**
     * Record the layout an import actually committed with, replacing whatever
     * this account last used for this header row.
     *
     * Called on commit rather than on preview for the reason CategoryAlias is:
     * a preview the user abandoned expressed no decision. It follows that a
     * borrowed layout the user accepted is saved as this account's own, so the
     * next import of the same file is a plain hit and stops asking.
     *
     * @param  list<string>  $headers
     * @param  array<string, int|bool>  $mapping
     */
    public static function remember(Account $account, array $headers, array $mapping): self
    {
        // forceFill for the owner: `user_id` is out of $fillable (see
        // BelongsToUser) and a layout belongs to the account's owner, not to
        // whoever is signed in — the ledger importer is reachable from a console
        // context too.
        $layout = static::query()->firstOrNew(
            ['account_id' => $account->id, 'signature' => ImportLayoutSignature::of($headers)],
        );

        $layout->forceFill([
            'user_id' => $account->user_id,
            'headers' => $headers,
            'mapping' => $mapping,
        ])->save();

        return $layout;
    }

    /**
     * A stable string for one mapping, so two of them can be compared as
     * answers rather than as arrays. Sorted because the mapping is built by
     * iterating a field list and a stored one comes back in insertion order —
     * the same answer can reach here keyed two ways.
     *
     * @param  array<string, int|bool>  $mapping
     */
    private static function mappingKey(array $mapping): string
    {
        ksort($mapping);

        return (string) json_encode($mapping);
    }

    /**
     * How this layout reads on the settings page: "Date ← Posting Date", one
     * entry per mapped column, in the mapping form's own field order so the
     * card and the preview list them the same way.
     *
     * @return array<string, string>
     */
    public function columnLabels(): array
    {
        $labels = [];
        foreach (['date' => 'Date', 'payee' => 'Payee', 'memo' => 'Memo', 'category' => 'Category',
            'amount' => 'Amount', 'debit' => 'Debit', 'credit' => 'Credit'] as $field => $label) {
            $index = $this->mapping[$field] ?? null;
            if (is_int($index) && isset($this->headers[$index])) {
                $labels[$label] = (string) $this->headers[$index];
            }
        }

        return $labels;
    }
}
