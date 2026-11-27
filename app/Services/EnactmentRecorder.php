<?php

namespace App\Services;

use App\Enactment\EnactmentAction;
use App\Models\EnactmentItem;
use Illuminate\Support\Carbon;

/**
 * The only thing that writes follow-ups.
 *
 * Called from inside DebtPlanApplier::apply() and
 * RetirementStrategyApplier::apply(), within their existing transactions, so a
 * rolled-back apply leaves no orphan list and a successful one can never land
 * the writes without the follow-ups that keep them honest.
 *
 * **Re-applying replaces what is still open and keeps what is done.** An
 * applied plan stays live and editable, so applying an edited version is
 * ordinary rather than exceptional — and without this, a second apply would
 * leave two near-identical unticked promises with no way to tell which was
 * live. Ticked rows are history: they record something the reader actually did
 * in the world, which no later edit can undo.
 *
 * The sentences arrive already written (see App\Enactment\EnactmentAction) and
 * are stored verbatim. Freezing them is what stops a plan edited next month
 * silently rewriting a promise the reader agreed to today.
 */
class EnactmentRecorder
{
    /**
     * @param  list<EnactmentAction>  $actions
     * @return int How many follow-ups were written.
     */
    public function record(
        string $sourceType,
        ?int $sourceId,
        string $sourceLabel,
        array $actions,
        ?Carbon $appliedAt = null,
    ): int {
        EnactmentItem::forUser()
            ->open()
            ->where('source_type', $sourceType)
            ->where('source_id', $sourceId)
            ->delete();

        $appliedAt ??= Carbon::now();

        foreach ($actions as $i => $action) {
            EnactmentItem::query()->create([
                'source_type' => $sourceType,
                'source_id' => $sourceId,
                // Truncated rather than validated: this is a copy of a name the
                // user already saved somewhere else, and a long one must not be
                // able to fail an apply that has otherwise succeeded.
                'source_label' => mb_substr($sourceLabel, 0, 60),
                'kind' => $action->kind,
                'subject' => mb_substr($action->subject, 0, 120),
                'title' => mb_substr($action->title, 0, 200),
                'detail' => $action->detail,
                'due_on' => $action->dueOn,
                'sort_order' => $i,
                'applied_at' => $appliedAt,
            ]);
        }

        return count($actions);
    }
}
