<?php

namespace App\Support;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Validation\ValidationException;

/**
 * The row-quota rule: a ceiling on how many rows of one table one user may own.
 *
 * Every other limit in this app is a *rate*, and a rate bounds nothing over a
 * day — 300 requests a minute is 432,000 creates, and one import commit writes
 * up to 2,000 transactions. On a host whose database, backups and uploads share
 * one disk, a signed-in account in a loop is a disk-full outage for everyone.
 * The ceilings in `finuoso.limits.rows` are set far above any real account, so
 * this only ever speaks to a script.
 *
 * Enforcement is generic rather than per controller: BelongsToUser's creating
 * hook asks, so every user-owned model is covered including ones added later,
 * and the two child models with no user_id of their own (BudgetItem,
 * TransactionSplit) ask from their own hooks. Bulk writers additionally ask for
 * the whole batch *before* the loop, so a file is refused whole rather than
 * written as far as the ceiling and then abandoned half-applied.
 *
 * **One COUNT per model per request.** A container singleton (so it is fresh per
 * request and per test) that counts once and then keeps its own tally as rows
 * are created, because an import commit creates 2,000 rows and 2,000 COUNTs
 * would cost more than the rows. Deletions within the same request are not
 * subtracted, which errs toward refusing — harmless at these ceilings.
 *
 * The refusal is a ValidationException rather than a bespoke exception because
 * every caller already renders one correctly: a redirect back with the message
 * for a plain form, a 422 whose unmatched key lands in the modal form's summary
 * alert, and `message` for anything calling through apiFetch.
 */
class RowQuota
{
    /** @var array<string, int> "Model:userId" => rows owned, as far as this request knows */
    private array $counts = [];

    /**
     * @param  class-string  $model  must provide a static quotaQuery(int $userId): Builder
     *
     * @throws ValidationException when adding would cross the ceiling
     */
    public function ensureRoom(string $model, int $userId, int $adding = 1): void
    {
        $key = $model.':'.$userId;
        $owned = $this->counts[$key] ??= $this->count($model, $userId);
        $limit = self::limitFor($model);

        if ($owned + $adding > $limit) {
            throw ValidationException::withMessages([
                'quota' => sprintf(
                    'This account has reached its limit of %s %s, so nothing was saved. '
                    .'If you genuinely need more, contact the operator.',
                    number_format($limit),
                    self::noun($model),
                ),
            ]);
        }
    }

    /**
     * Record rows that were actually created. Kept apart from ensureRoom() so a
     * batch pre-check does not count its rows twice: the batch asks for room for
     * all of them, and then each row's own creating hook both asks and records.
     */
    public function record(string $model, int $userId, int $added = 1): void
    {
        $key = $model.':'.$userId;
        $this->counts[$key] = ($this->counts[$key] ?? $this->count($model, $userId)) + $added;
    }

    public static function limitFor(string $model): int
    {
        $rows = config('finuoso.limits.rows', []);

        return (int) ($rows[$model] ?? $rows['default'] ?? PHP_INT_MAX);
    }

    private function count(string $model, int $userId): int
    {
        /** @var Builder $query */
        $query = $model::quotaQuery($userId);

        return $query->count();
    }

    /** "tracking entries" from TrackingEntry — the refusal should name the thing. */
    private static function noun(string $model): string
    {
        return str(class_basename($model))->snake(' ')->plural()->toString();
    }
}
