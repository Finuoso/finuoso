<?php

namespace App\Services;

use App\Enactment\CloseoutEnactment;
use App\Enums\BalanceReadingKind;
use App\Models\DebtAccount;
use App\Models\DebtBalanceReading;
use App\Models\EnactmentItem;
use App\Models\SavingsGoal;
use App\Support\CloseoutPreview;
use App\Support\CloseoutRequest;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Recording that a savings goal has served its purpose, or that a debt has been
 * paid off, or — the case this exists for — both at once.
 *
 * Until this, neither record had a conclusion. A finished goal sat at *Fully
 * funded* for ever or was deleted outright; a paid-off debt was frozen at zero
 * by DebtPlanApplier, which refuses to delete it because "whether to remove a
 * paid-off card is the user's call", and then offered no call but Remove. Most
 * often the two are one moment: the savings built toward a debt go out and clear
 * it, and today the app sees only half of that — GoalSeeds hands a lump-sum
 * action the goal's balance as *a number captured into params and never read
 * again*, so applying zeroes the debt and leaves the goal reporting money that
 * is gone.
 *
 * Four things hold it together, and three of them are DebtPlanApplier's.
 *
 * **preview() is pure and apply() is one transaction.** It is a one-way write —
 * no snapshot, no undo beyond Reopen — so the safety is the preview rendered
 * into the confirm before anything is written. Unlike an applied plan, the lines
 * depend on what the reader has typed, which is why preview() is reached from an
 * endpoint as the modal is filled in rather than rendered with the page. That is
 * also what keeps the figures the modal quotes and the figures this writes one
 * answer rather than two.
 *
 * **The follow-ups are translated before anything is written.** apply() mutates
 * the goal and the debt in place, and every sentence quotes the *old* figures —
 * asked afterwards, "it is still $8,400 until the payment goes out" would
 * compare the new state with itself and read as no change at all. The exact
 * ordering DebtPlanApplier documents, for the exact same reason.
 *
 * **A closing goal is frozen and detached, not zeroed in place.** Its
 * currentAmount() is a live SUM over linked accounts, so there is no writing a
 * closing balance onto it while it is still reading one; and a finished goal
 * left linked would go on re-reporting itself as funded from a ledger it no
 * longer has any claim on. AccountLinkReleaser::releaseGoal() is that move, and
 * is shared rather than repeated.
 *
 * **Nothing is deleted, and nothing else is touched.** A closed debt keeps its
 * minimum, its budget category and its account link; a closed goal keeps its
 * target and its history. That is what makes Reopen restore the record rather
 * than a husk of it, and it is the same clamp-and-keep stance Account::deleting
 * and AccountLinkReleaser already take.
 *
 * See the close-out rules in docs/savings-goal-rules.md and docs/debt-rules.md.
 */
class CloseoutService
{
    public function __construct(
        private AccountLinkReleaser $releaser,
        private CloseoutEnactment $enactment,
        private EnactmentRecorder $recorder,
    ) {}

    /**
     * Every change this close-out would make. Writes nothing.
     */
    public function preview(CloseoutRequest $request): CloseoutPreview
    {
        $lines = [];
        $leftover = 0.0;
        $links = [];

        if ($request->goal !== null) {
            $saved = $request->goal->currentAmount();
            $leftover = round(max(0.0, $saved - $request->amount), 2);

            $lines[] = ['label' => (string) $request->goal->name, 'from' => $saved, 'to' => $leftover];
            $links = $request->goal->accounts->pluck('name')->all();
        }

        if ($request->debt !== null) {
            $owed = round((float) $request->debt->balance, 2);

            $lines[] = [
                'label' => (string) $request->debt->name,
                'from' => $owed,
                'to' => round(max(0.0, $owed - $request->amount), 2),
            ];
        }

        if ($request->leftoverTo !== null && $leftover > 0) {
            $into = round((float) $request->leftoverTo->current_amount, 2);

            $lines[] = [
                'label' => (string) $request->leftoverTo->name,
                'from' => $into,
                'to' => round($into + $leftover, 2),
            ];
        }

        return CloseoutPreview::of(
            lines: $lines,
            leftover: $leftover,
            leftoverTo: $request->leftoverTo?->name,
            linksReleased: $links,
            // The **stored** minimum, deliberately not effectiveMinimumPayment().
            // That clamp exists for figures feeding a live projection, and its
            // own docblock says it is "never for the stored value itself, which
            // an edit form must still show unclamped". This is closer to the edit
            // form than to a projection: it answers "what does this debt cost me
            // each month", and a debt already sitting at $0 — which is exactly
            // the debt somebody closes out — clamps to $0 and would report that
            // finishing it frees nothing, when the standing payment is the whole
            // point of the sentence.
            freedPayment: $request->debt === null
                ? null
                : round((float) $request->debt->minimum_payment, 2),
            writesFollowUp: $this->enactment->for($request, $leftover) !== [],
            noFollowUpReason: $this->noFollowUpReason($request),
        );
    }

    /**
     * Commit it. One transaction: a close-out that emptied a goal and then
     * failed to clear the debt would leave the reader with neither the money
     * nor the record of where it went.
     */
    public function apply(CloseoutRequest $request, ?Carbon $now = null): void
    {
        $now ??= Carbon::now();

        // Before anything is written — see the class docblock. The leftover has
        // to be worked out here too, for the same reason: releaseGoal() rewrites
        // current_amount, so asking afterwards would measure the closing balance
        // against itself.
        $leftover = $request->goal === null
            ? 0.0
            : round(max(0.0, $request->goal->currentAmount() - $request->amount), 2);

        $follow = $this->enactment->for($request, $leftover);

        DB::transaction(function () use ($request, $leftover, $follow, $now) {
            if ($request->goal !== null) {
                $this->closeGoal($request, $leftover, $now);
            }

            if ($request->leftoverTo !== null && $leftover > 0) {
                // increment() rather than a read-modify-write: two close-outs
                // landing on one destination in the same second must not lose
                // one of them, and nothing here needs the resulting figure.
                $request->leftoverTo->increment('current_amount', $leftover);
            }

            if ($request->debt !== null) {
                $this->closeDebt($request->debt, $now);
            }

            if ($follow !== []) {
                // Inside the transaction, the EnactmentRecorder contract: the
                // writes above have just made the app's records a claim about
                // the world, and this list is the record that nobody has made
                // that claim true yet.
                $this->recorder->record(
                    EnactmentItem::SOURCE_CLOSEOUT,
                    $request->debt->id,
                    (string) $request->debt->name,
                    $follow,
                    $now,
                );
            }
        });
    }

    /**
     * Undo a close-out that should not have happened.
     *
     * Deliberately narrow. It clears the flag and puts a debt's balance back,
     * and it does **not** re-link a goal's accounts — AccountLinkReleaser does
     * not restore links either when Accounts is switched back on, and guessing
     * which accounts a goal used to read would be inventing a fact the app threw
     * away on purpose. The confirm says so before the close-out, not after.
     *
     * Open follow-ups for the debt go with it: they were written to say the
     * payment had not happened yet, and a reader reopening the debt is saying it
     * did not happen at all. Ticked ones stay, the recorder's own rule — they
     * record something the reader actually did, which no later edit undoes.
     */
    public function reopen(SavingsGoal|DebtAccount $record): void
    {
        DB::transaction(function () use ($record) {
            if ($record instanceof SavingsGoal) {
                $record->forceFill([
                    'closed_at' => null,
                    'closed_spent' => null,
                    'closed_note' => null,
                ])->save();

                return;
            }

            EnactmentItem::forUser()
                ->open()
                ->where('source_type', EnactmentItem::SOURCE_CLOSEOUT)
                ->where('source_id', $record->id)
                ->delete();

            $record->forceFill([
                'balance' => $record->closed_balance ?? $record->balance,
                'closed_at' => null,
                'closed_balance' => null,
            ])->save();

            DebtBalanceReading::record($record, BalanceReadingKind::Baseline);
        });
    }

    private function closeGoal(CloseoutRequest $request, float $leftover, Carbon $now): void
    {
        $goal = $request->goal;

        // Freeze first: a linked goal cannot be given a closing balance while
        // current_amount is not the figure anything reads.
        if ($goal->accounts->isNotEmpty()) {
            $this->releaser->releaseGoal($goal);
        }

        $goal->forceFill([
            'current_amount' => $leftover,
            'closed_at' => $now,
            'closed_spent' => round($request->amount, 2),
            // Defaults to the debt's name, and the default lives here rather
            // than in the controller so a request built any other way still gets
            // it. Frozen at write time, the source_label rule: the debt may be
            // renamed or deleted, and "spent on Chase Sapphire" should keep
            // saying what was true on the day. Truncated rather than validated,
            // for the same reason the recorder truncates — a long name must not
            // be able to fail a close-out that has otherwise succeeded.
            'closed_note' => match (true) {
                $request->note !== null => mb_substr($request->note, 0, 120),
                $request->debt !== null => mb_substr((string) $request->debt->name, 0, 120),
                default => null,
            },
        ])->save();
    }

    private function closeDebt(DebtAccount $debt, Carbon $now): void
    {
        // The balance goes to zero rather than down by the amount paid. A
        // close-out is the reader saying this debt is finished, not that a
        // payment was made against it — a payment that leaves a balance is an
        // edit, or a lump-sum action, and both already exist.
        $debt->forceFill([
            'closed_balance' => round((float) $debt->balance, 2),
            'balance' => 0,
            'closed_at' => $now,
        ])->save();

        // Zeroed by the close-out, not paid down to zero by a reading: a
        // baseline, so a later reopen never reads as the whole balance paid.
        DebtBalanceReading::record($debt, BalanceReadingKind::Baseline);
    }

    /**
     * Why no follow-up will be written, in the reader's own terms.
     *
     * Null when one will be. The three silences are different and the modal
     * should not present them alike: one is "you have already done it", one is
     * "there is nobody to do anything with", and one is "nothing is moving".
     */
    private function noFollowUpReason(CloseoutRequest $request): ?string
    {
        if (! $request->hasCounterparty()) {
            return 'Nothing goes on a follow-up list: there is nobody to settle this with.';
        }

        if ($request->amount <= 0) {
            return 'Nothing goes on a follow-up list: no money is moving.';
        }

        if ($request->alreadyPaid) {
            return 'Nothing goes on a follow-up list: you have already made this payment.';
        }

        return null;
    }
}
