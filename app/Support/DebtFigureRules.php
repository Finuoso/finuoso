<?php

namespace App\Support;

use Illuminate\Validation\ValidationException;

/**
 * The two agreements a debt's own figures have to keep, in one place.
 *
 * They were inline in `DebtAccountController` while the edit modal was the only
 * door onto `balance` and `minimum_payment`. The balance review is a second
 * writer, so they move here: a rule enforced by one of two writers is a rule the
 * other one silently breaks, and both of these have a stored invariant behind
 * them rather than a preference.
 *
 * Each takes the attribute name to report under, because the two callers key
 * their errors differently — a single field on the modal, `debts.7.balance` in
 * the review's keyed rows — and a message painted onto the wrong control is a
 * form that looks broken for no visible reason.
 */
final class DebtFigureRules
{
    /**
     * A minimum above the balance it is against is never a real figure — but
     * only while the balance is positive.
     *
     * A cleared debt is frozen at $0 with its old minimum left in place on
     * purpose (the debt plans rule's cleared-debt clamp in docs/debt-rules.md),
     * and that stored minimum stays `required|gt:0`, so gating this on
     * balance > 0 is what keeps a no-op re-save of an already-cleared debt
     * possible at all.
     *
     * Checked against the **final** balance rather than as a validation rule on
     * the posted field: a linked account's balance overrides whatever was
     * posted, and a rule comparing to the pre-override figure would reject a
     * linked debt on the value it is about to discard.
     */
    public static function assertMinimumFitsBalance(float $balance, float $minimum, string $attribute): void
    {
        if ($balance > 0 && $minimum > $balance) {
            throw ValidationException::withMessages([
                $attribute => 'The minimum payment cannot be more than the balance.',
            ]);
        }
    }

    /**
     * A balance may not be written below the target it is heading for.
     *
     * The edit modal keeps this as `balance_target` → `lt:balance` on the
     * posted pair. The review posts a balance and no target, so the same
     * invariant has to be checked against the **stored** one — otherwise a debt
     * with a $500 stopping point could be written down to $400 through this one
     * door and through no other, leaving `DebtPayoffCalculator`'s target floor
     * holding a balance already beneath it.
     *
     * The message names the target and sends the reader to the debt itself,
     * because changing a target is an edit rather than a confirmation and does
     * not belong on a review screen.
     */
    public static function assertBalanceClearsTarget(float $balance, ?float $target, string $attribute): void
    {
        if ($target !== null && $balance <= $target) {
            throw ValidationException::withMessages([
                $attribute => 'This debt stops at '.Money::plain($target)
                    .'. Edit the debt itself to change where it stops.',
            ]);
        }
    }
}
