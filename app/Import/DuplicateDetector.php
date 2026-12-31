<?php

namespace App\Import;

use App\Models\Account;
use App\Models\Transaction;
use App\Support\DayRange;
use App\Support\Money;
use DateTimeImmutable;

/**
 * The dedupe rule's two tiers for one batch of incoming rows against one
 * account, whatever the batch came from. Both tiers flag and neither decides:
 * the CSV preview leaves a flagged row unticked, and bank sync holds it for
 * review rather than writing it. See the dedupe rule in docs/csv-import-rules.md.
 *
 * One instance per batch: the exact tier also catches a row repeated within
 * the batch itself, which is state the instance carries.
 */
final class DuplicateDetector
{
    /** How far apart two same-amount rows may be dated and still be flagged as a possible duplicate. */
    public const NEAR_MATCH_DAYS = 3;

    /** @var array<string, int> fingerprint => the id of a ledger row carrying it */
    private array $existing;

    /** @var array<string, true> */
    private array $seenInBatch = [];

    public function __construct(private readonly Account $account)
    {
        $this->existing = $account->transactions()->pluck('id', 'fingerprint')->all();
    }

    /**
     * The exact tier, asked once per incoming row in batch order: true when the
     * account already holds this fingerprint or an earlier row of the batch
     * carried it. A null fingerprint (a row that failed to parse) is never a
     * duplicate and is not recorded.
     */
    public function isExactDuplicate(?string $fingerprint): bool
    {
        if ($fingerprint === null) {
            return false;
        }

        $duplicate = isset($this->existing[$fingerprint]) || isset($this->seenInBatch[$fingerprint]);
        $this->seenInBatch[$fingerprint] = true;

        return $duplicate;
    }

    /**
     * The ledger row the exact tier would flag this fingerprint against, or
     * null when there is none — including a repeat within the batch, which has
     * no ledger row yet. Read-only: asking does not count the row as seen. Bank
     * sync records it on a held row so its owner can be shown what it matched.
     */
    public function existingId(?string $fingerprint): ?int
    {
        return $fingerprint === null ? null : ($this->existing[$fingerprint] ?? null);
    }

    /**
     * The second, softer dedupe tier: a row the fingerprint did not catch,
     * but whose amount matches an existing row dated within a few days. The
     * fingerprint misses exactly the rows whose payee is not the bank's own
     * string — a manual entry typed before the export existed, or an import
     * renamed before imported fingerprints were frozen. Posting lag is why
     * the date is a window rather than an equality.
     *
     * **One-to-one**: an existing row is claimed by at most one incoming row,
     * nearest date first, so two genuine $5 coffees on consecutive days
     * cannot both be flagged against the single one already in the ledger.
     * Existing rows whose fingerprint appears in the batch are left out of the
     * pool entirely — the exact tier already accounts for them. It flags and
     * never decides; see the dedupe rule in docs/csv-import-rules.md. A flagged
     * row also gains `matched_id`, the claimed ledger row's id, beside the
     * `duplicate_of` the preview prints.
     *
     * @param  list<array<string, mixed>>  $rows  each with date, amount, fingerprint, error, duplicate, possible_duplicate and duplicate_of
     * @return list<array<string, mixed>>
     */
    public function flagNearMatches(array $rows): array
    {
        $candidates = array_filter($rows, fn (array $row) => $row['error'] === null && ! $row['duplicate']);
        if ($candidates === []) {
            return $rows;
        }

        $dates = array_column($candidates, 'date');
        $window = self::NEAR_MATCH_DAYS;
        $inBatch = array_flip(array_filter(array_column($rows, 'fingerprint')));

        $pool = $this->account->transactions()
            ->where(DayRange::between(
                'date',
                (new DateTimeImmutable(min($dates)))->modify("-{$window} days"),
                (new DateTimeImmutable(max($dates)))->modify("+{$window} days"),
            ))
            ->orderBy('id')
            ->get(['id', 'date', 'amount', 'payee', 'fingerprint'])
            ->reject(fn (Transaction $existing) => isset($inBatch[$existing->fingerprint]))
            ->groupBy(fn (Transaction $existing) => Money::plain($existing->amount));

        // Every pairing within the window, then taken nearest-first, so a row
        // dated exactly on the existing one wins it over a neighbour a day off
        // whatever order the batch lists them in.
        $pairs = [];
        foreach ($candidates as $index => $row) {
            $day = new DateTimeImmutable($row['date']);
            foreach ($pool->get(Money::plain($row['amount']), []) as $existing) {
                $distance = $day->diff(new DateTimeImmutable($existing->date->toDateString()))->days;
                if ($distance <= $window) {
                    $pairs[] = [$distance, $index, $existing];
                }
            }
        }
        usort($pairs, fn (array $a, array $b) => [$a[0], $a[1], $a[2]->id] <=> [$b[0], $b[1], $b[2]->id]);

        $claimed = [];
        foreach ($pairs as [, $index, $existing]) {
            if (isset($claimed[$existing->id]) || $rows[$index]['possible_duplicate']) {
                continue;
            }
            $claimed[$existing->id] = true;
            $rows[$index]['possible_duplicate'] = true;
            $rows[$index]['duplicate_of'] = [
                'date' => $existing->date->toDateString(),
                'payee' => $existing->payee,
            ];
            $rows[$index]['matched_id'] = $existing->id;
        }

        return $rows;
    }
}
