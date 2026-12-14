<?php

namespace App\Enums;

/**
 * Why the payment axis cannot fully say what a payment level costs the reader,
 * and what would close the gap.
 *
 * Two facts decide it, both already held by App\Support\PaymentCapacity: does
 * the year carry any budget at all, and does any debt name the budget category
 * that pays it. Crossed, they make four states, and the point of naming them is
 * that they need four *different* sentences and three different severities:
 *
 *   NoBudget         — nothing budgeted, nothing linked. The first step is a
 *                      budget, not a link: a budget on its own already bands
 *                      the chart out of unallocated income, and linking is
 *                      optional. Informational, because this is a setup step
 *                      rather than something broken.
 *   LinkedNoBudget   — a debt names a category and the year has no budget. The
 *                      reader did the optional thing and the required thing is
 *                      still missing, so this warns.
 *   LinkedUnbudgeted — a debt names a category, the year is budgeted, and that
 *                      category carries nothing. Also warns: the reader said
 *                      "this line pays these debts" and then funded it with
 *                      nothing, so the bands quietly pay the debts out of
 *                      income budgeted to nothing instead.
 *   Unlinked         — the year is budgeted and no debt names a category. The
 *                      chart works, on the conservative reading that the
 *                      minimums come out of income budgeted to nothing; a line
 *                      that already pays them counts only once linked, so
 *                      linking can raise the bands. Muted, because the reading
 *                      understates rather than overstates (the unlinked-line
 *                      rule in docs/debt-rules.md).
 *
 * The first two are `PaymentCapacity::blind()` — no bands are drawn at all, so
 * their copy may say the funding bands are missing. **The last two must not**:
 * the bands are on screen there, and telling a reader they are missing while
 * they look at them is the class of confident wrong answer this whole layer
 * exists to stop. That is why the copy lives on the case rather than being
 * composed from a fragment plus a flag.
 *
 * The copy lives here for the same reason TransferOfferVerdict's does: it had
 * been written inline at two call sites, and the two had already drifted ("The
 * curve is still real" on the Overview against "The curve below is still real"
 * in the partial's default) while the Overview re-derived from the reconciler a
 * fact the capacity was already carrying.
 *
 * **Two surfaces now, one set of states.** A retirement account names the
 * budget line that funds it exactly as a debt names the line that pays it, so
 * all four states happen on the contribution axis too — including the one this
 * paragraph used to say could not. What does not carry over is a single word of
 * the copy, which is why FundingSurface picks between two complete sets rather
 * than a shared sentence taking a noun. Note in particular that Unlinked is
 * *milder* on the contribution axis: a pre-tax payroll deduction never touches
 * the income a budget can see, so an unlinked retirement account is often the
 * correct state rather than an unfinished one.
 */
enum FundingGap: string
{
    case NoBudget = 'no_budget';

    case LinkedNoBudget = 'linked_no_budget';

    case LinkedUnbudgeted = 'linked_unbudgeted';

    case Unlinked = 'unlinked';

    /**
     * The Bootstrap alert modifier. A three-step ladder rather than one tone:
     * a warning that fires in every state is a warning nobody reads, and the
     * two linked states are the ones holding a contradiction the reader
     * created and can resolve.
     */
    public function alertClass(): string
    {
        return match ($this) {
            self::NoBudget => 'alert-info',
            self::LinkedNoBudget, self::LinkedUnbudgeted => 'alert-warning',
            self::Unlinked => 'alert-secondary',
        };
    }

    public function message(int $year, FundingSurface $surface = FundingSurface::Debt): string
    {
        if ($surface === FundingSurface::Contribution) {
            return match ($this) {
                self::NoBudget => "There's no {$year} budget yet, so this cannot say which of "
                    .'these contributions you could actually make. The curve is still real — only '
                    .'the funding bands are missing.',
                self::LinkedNoBudget => 'Your accounts name the budget line that funds them, but '
                    ."there is no {$year} budget for it to draw on — so this cannot say which of "
                    .'these contributions you could actually make. The curve is still real — only '
                    .'the funding bands are missing.',
                self::LinkedUnbudgeted => 'Your accounts name a budget line, but it carries no '
                    ."{$year} amount — so these bands fund your contributions out of income your "
                    .'budget assigns to nothing rather than out of that line.',
                self::Unlinked => 'None of your accounts name the budget line that funds them, so '
                    .'these bands cannot show what you have set aside for retirement. Linking is '
                    .'optional, and a contribution taken pre-tax from your pay never touches your '
                    .'budget at all.',
            };
        }

        return match ($this) {
            self::NoBudget => "There's no {$year} budget yet, so this cannot say which of these "
                .'payments you could actually make. The curve is still real — only the funding '
                .'bands are missing.',
            self::LinkedNoBudget => 'Your debts are linked to a budget category, but there is no '
                ."{$year} budget for it to draw on — so this cannot say which of these payments "
                .'you could actually make. The curve is still real — only the funding bands are '
                .'missing.',
            self::LinkedUnbudgeted => 'Your debts are linked to a budget category, but it carries '
                ."no {$year} amount — so these bands fund them out of income your budget assigns "
                .'to nothing rather than out of your debt lines.',
            // Not "linking only sharpens which line the money comes from", which
            // it used to say and which is false: a line that already pays the
            // debts is invisible until they are linked to it, so linking can
            // raise every band by that line's whole budget.
            self::Unlinked => 'None of your debts name the budget category that pays them, so '
                .'these bands count their minimums as paid out of income your budget assigns to '
                .'nothing. If a line in your budget already pays them, link your debts to it: the '
                .'bands then count that line too, and can reach higher.',
        };
    }

    /**
     * The fix travels with the notice: "link a debt" is the wrong instruction
     * for a reader whose debt is already linked, and sends them to redo what
     * they did.
     */
    public function actionLabel(int $year, FundingSurface $surface = FundingSurface::Debt): string
    {
        if ($surface === FundingSurface::Contribution) {
            return match ($this) {
                self::NoBudget => "Set up your {$year} budget",
                self::LinkedNoBudget, self::LinkedUnbudgeted => 'Budget for that category',
                self::Unlinked => 'Link an account to its budget line',
            };
        }

        return match ($this) {
            self::NoBudget => "Set up your {$year} budget",
            self::LinkedNoBudget, self::LinkedUnbudgeted => 'Budget for that category',
            self::Unlinked => 'Link a debt to its budget category',
        };
    }

    /** Route name for the link that closes the gap. */
    public function actionRoute(FundingSurface $surface = FundingSurface::Debt): string
    {
        if ($surface === FundingSurface::Contribution) {
            return match ($this) {
                self::NoBudget, self::LinkedNoBudget, self::LinkedUnbudgeted => 'budget.index',
                self::Unlinked => 'retirement.accounts',
            };
        }

        return match ($this) {
            self::NoBudget, self::LinkedNoBudget, self::LinkedUnbudgeted => 'budget.index',
            self::Unlinked => 'debt-advisor.debts',
        };
    }
}
