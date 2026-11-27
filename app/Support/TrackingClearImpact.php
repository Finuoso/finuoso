<?php

namespace App\Support;

use App\Models\TrackingEntry;
use App\Services\TransactionSummaryService;

/**
 * Everything the clear-these-months confirmation has to be honest about, in one
 * place so the endpoint and its tests read the same definition —
 * BudgetYearDeletionImpact's shape, for its reasons, and counted on demand for
 * the same one: a count baked in at page render goes stale, and it is about to
 * be quoted as the scope of something irreversible.
 *
 * Two of the four figures are here because nothing else on the screen would say
 * them.
 *
 * `notes` is typed prose that dies with its row. A tracking note lives *on* the
 * entry — clearing a single cell's amount has always taken its note with it (see
 * upsertCell's delete branch) — so a month of notes disappears silently unless
 * the confirm counts them apart from the figures.
 *
 * `ledger_cells` is the other half of the round trip, and is what stops Clear
 * reading as a dead end: a stored cell suppresses its ghost, so the only way
 * back to "show me what my ledger says" is to remove the row. Saying how many
 * cells come back as ghosts turns the destructive action into the first step of
 * a two-step one. It is **null** rather than 0 when Accounts is off, so the copy
 * can stay silent rather than claim a zero it did not measure — the same guard
 * TrackingController::index() already puts in front of $actuals.
 */
class TrackingClearImpact
{
    /**
     * @param  array<int, int>  $months
     * @return array<string, mixed>
     */
    public static function make(int $year, array $months, TransactionSummaryService $summary): array
    {
        $entries = TrackingEntry::forUser()->where('year', $year)
            ->whereIn('month', $months)
            ->get(['category_id', 'note']);

        return [
            'year' => $year,
            'months' => array_values($months),
            'entries' => $entries->count(),
            'categories' => $entries->pluck('category_id')->unique()->count(),
            'notes' => $entries->whereNotNull('note')->count(),
            'ledger_cells' => CurrentUser::accountsEnabled()
                ? count(MonthKeys::only($summary->totalsForYear($year), $months))
                : null,
        ];
    }
}
