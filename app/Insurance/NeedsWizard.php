<?php

namespace App\Insurance;

use App\Enums\InsuranceLineItemKind;
use App\Wizards\WizardSequence;

/**
 * The guided needs-analysis setup's steps: an intro, one screen per line-item
 * kind, a review.
 *
 * The middle steps are **derived from InsuranceLineItemKind::cases()** rather
 * than enumerated, which is the point of this class: the wizard's shape follows
 * the model's, so a sixth kind would grow a sixth step with no edit here and no
 * view holding a list that could fall behind. The sequence mechanics are
 * App\Wizards (docs/wizard-rules.md); this only says what the steps are.
 */
final class NeedsWizard
{
    /** @return list<InsuranceLineItemKind> */
    public static function kinds(): array
    {
        return InsuranceLineItemKind::cases();
    }

    public static function sequence(): WizardSequence
    {
        return WizardSequence::of(array_map(fn (InsuranceLineItemKind $kind) => [
            'payload' => $kind,
            'label' => self::label($kind),
        ], self::kinds()));
    }

    /**
     * How the Next button names a kind's screen.
     *
     * `sectionHeading()` is the right source — it is the plural the step's own
     * header uses, so the button names the screen it leads to — but its
     * parenthetical exists to explain the *counting* on a grid section row
     * ("Liabilities (balance owed that year)"), and dragged onto a button it
     * makes for a very long label saying nothing the next screen will not.
     */
    private static function label(InsuranceLineItemKind $kind): string
    {
        $heading = $kind->sectionHeading();

        return mb_strtolower(trim(preg_replace('/\s*\(.*$/', '', $heading) ?? $heading));
    }
}
