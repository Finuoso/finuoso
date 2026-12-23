<?php

namespace App\Guidance\Rules;

use App\Guidance\Arrival;
use App\Guidance\Cadence;
use App\Guidance\GuidanceRule;
use App\Guidance\Nudge;
use App\Guidance\NudgeAction;
use App\Models\DebtAccount;
use App\Models\User;
use App\Services\CloseoutService;
use App\Support\CloseoutPartners;
use App\Support\CloseoutRequest;
use Illuminate\Support\Number;

/**
 * A debt that has reached its endpoint and is still sitting in the advisor.
 *
 * The data-backed core of two catalog entries that were both waiting on
 * something else. §1.9 `payoff-freed-payment` keyed off `rollover = false` and
 * offered to turn rollover on; §7.5 `debt-freed-payment-idle` wanted to notice
 * that neither `extra_payment` nor a transfer budget had risen, and ROADMAP.md
 * says it should land with the extra-payment stacking redesign. Neither of those
 * is built, and this does not need them: the moment itself is the thing worth
 * naming, and §7.5's own words for it are *"the single highest-leverage moment
 * in anyone's plan, and it passes unremarked today"*.
 *
 * It is also the other half of a decision DebtPlanApplier has always deferred.
 * Applying a plan that clears a card freezes it at zero and refuses to delete
 * it, because "whether to remove a paid-off card is the user's call" — and
 * docs/enactment-rules.md lists a cleared debt as emitting no follow-up on the
 * grounds that "closing the card is a decision the confirm modal already hands
 * back". This is where that hand-back lands.
 *
 * ## Disjointness
 *
 * Every other debt rule concerns a debt that is still owed — a rate stepping up,
 * a charge drifting, a budget that will not fund the minimums — and none of them
 * has anything to say about a balance of zero. DebtNeverPaysOffRule is the one
 * that reads the whole portfolio rather than a single debt, and a portfolio
 * carrying a cleared card is not thereby one whose payments fail to cover its
 * interest, so the two firing together would be two true and unrelated things.
 * Per-family suppression is still unbuilt (§0.1), which is why that is worth
 * checking rather than assuming.
 */
class DebtPaidOffRule extends GuidanceRule
{
    public function __construct(private CloseoutService $closeout) {}

    public function key(): string
    {
        return 'debt-paid-off';
    }

    public function label(): string
    {
        return 'A debt has been paid off';
    }

    public function description(): string
    {
        return 'Debts sitting at their payoff endpoint that have not been closed out.';
    }

    /**
     * Just above goal-reached, and for the same reason it is not higher: good
     * news that frees money, never urgent. A debt one carries a little more than
     * a goal one because a stale open debt also keeps a stale minimum in front
     * of the reader on the Debts tab.
     */
    public function priority(): int
    {
        return 57;
    }

    public function cadence(): Cadence
    {
        return Cadence::Monthly;
    }

    public function dormantReason(User $user): ?string
    {
        return DebtAccount::forUser()->open()->doesntExist()
            ? 'once you are tracking a debt'
            : null;
    }

    public function evaluate(User $user): ?Nudge
    {
        $cleared = $this->candidates()->orderByDesc('minimum_payment')->get();

        if ($cleared->isEmpty()) {
            return null;
        }

        $count = $cleared->count();
        $debt = $cleared->first();

        if ($count > 1) {
            return new Nudge(
                key: $this->key(),
                title: "{$count} debts are paid off",
                body: "{$count} of your debts have reached the balance you were aiming for and are "
                    .'still in the advisor. Closing them out keeps the record and takes them out of '
                    .'your projections.',
                ctaLabel: 'Close them out',
                ctaUrl: Arrival::url(route('debt-advisor.debts'), $this->key()),
                context: $this->context($cleared->pluck('id')->all()),
            );
        }

        return new Nudge(
            key: $this->key(),
            title: "{$debt->name} is paid off",
            body: $this->body($debt),
            ctaLabel: "Close out {$debt->name}",
            ctaUrl: Arrival::url(route('debt-advisor.debts'), $this->key(), $debt->id, 'closeout'),
            context: $this->context([$debt->id]),
            action: $this->action($debt),
        );
    }

    /**
     * Close it out here, where closing it asks nothing.
     *
     * The close-out dialog has two questions, and this is only offered when
     * neither has anything to ask: a balance still owed (a debt being kept at a
     * target) has a payment whose timing only the reader knows, and an open goal
     * holding money may be where the payoff came from.
     */
    private function action(DebtAccount $debt): ?NudgeAction
    {
        if (round((float) $debt->balance, 2) > 0 || CloseoutPartners::openGoals() !== []) {
            return null;
        }

        return new NudgeAction(
            token: 'debt:'.$debt->id,
            label: 'Close it out',
            confirmTitle: "Close out {$debt->name}?",
            confirmText: "It leaves your payoff projections and stops claiming budget. The record and today's date are kept on the Debts tab, where you can reopen it.",
            // Offered only when the dialog behind the link has nothing left to ask.
            replacesCta: true,
        );
    }

    public function act(User $user, Nudge $nudge): string
    {
        $debt = $this->candidates()->findOrFail($nudge->context['debt_ids'][0]);
        $this->closeout->apply(new CloseoutRequest(goal: null, debt: $debt, amount: 0.0, alreadyPaid: true));

        return "{$debt->name} is paid off.";
    }

    /**
     * The freed payment is the reason to say anything at all, so it leads —
     * but only where there is one to name.
     *
     * It quotes the **stored** minimum rather than effectiveMinimumPayment(),
     * whose clamp would answer $0 for precisely the debt this rule fires on and
     * so would report that finishing it frees nothing. The figure is what the
     * reader themselves told Finuoso the debt costs each month, and the wording
     * says so rather than claiming to know what their bank is still pulling.
     */
    private function body(DebtAccount $debt): string
    {
        $minimum = round((float) $debt->minimum_payment, 2);

        $opening = $minimum > 0
            ? sprintf(
                'That is %s a month you had been putting toward it. ',
                Number::currency($minimum),
            )
            : '';

        return $opening
            .'Closing it out keeps the record and the date, takes it out of every payoff '
            .'projection, and stops it claiming budget it no longer needs.';
    }

    /** @param  list<int>  $debtIds */
    private function context(array $debtIds): array
    {
        return ['debt_ids' => $debtIds];
    }

    /**
     * Open debts at or under their endpoint.
     *
     * `balance_target` is the debt's own finish line and null means zero, which
     * is what the coalesce says — the same `balance <= target` test
     * DebtPayoffCalculator marks a debt `done` on. Raw rather than whereColumn()
     * because there is a coalesce in the way, and the expression is identical in
     * SQLite and MySQL so it needs no per-driver branch (scopeOrdered's own
     * reasoning on savings goals).
     */
    private function candidates()
    {
        return DebtAccount::forUser()->open()
            ->whereRaw('balance <= coalesce(balance_target, 0)');
    }
}
