<?php

namespace App\Wizards;

use Illuminate\Http\Request;

/**
 * The screens of one guided flow: an intro, the middle steps, a review.
 *
 * Extracted from the needs-analysis setup when the next-year budget wizard
 * became the second flow of its kind, and shaped by both (docs/wizard-rules.md).
 * Steps are addressed by a plain integer index — 0 is the intro, 1..n are the
 * middle steps in the order given, n+1 is the review — because an index is what
 * a posted hidden field can carry safely, and an out-of-range one **clamps**
 * rather than 404s: a reader who double-submits Back off the front of the flow
 * should land on the intro, not on an error page.
 *
 * An instance rather than statics because the middle steps are not always fixed
 * by the code. The needs analysis derives them from an enum; the budget wizard
 * from which cash-flow sections this user has lines in. Either way a flow states
 * its steps once, here, and no view holds a list that could fall behind.
 */
final readonly class WizardSequence
{
    /**
     * @param  list<array{payload: mixed, label: string}>  $steps  the middle steps; `label` is
     *                                                             how the Next button names the step ("Next: expenses")
     */
    private function __construct(private array $steps) {}

    /** @param  list<array{payload: mixed, label: string}>  $steps */
    public static function of(array $steps): self
    {
        return new self(array_values($steps));
    }

    public function at(int $index): WizardStep
    {
        return new WizardStep($this, max(0, min($index, $this->last())));
    }

    public function first(): WizardStep
    {
        return $this->at(0);
    }

    /**
     * The step a post asks for. Back and Next are the same controller action:
     * the posted `step` is where to go, not where you were (the `_next-step`
     * partial carries the default; a pressed button's own value overrides it).
     */
    public function fromRequest(Request $request): WizardStep
    {
        return $this->at((int) $request->input('step', 0));
    }

    /** The review's index. */
    public function last(): int
    {
        return count($this->steps) + 1;
    }

    /** What a middle step is about, or null for the intro and the review. */
    public function payload(int $index): mixed
    {
        return $this->steps[$index - 1]['payload'] ?? null;
    }

    public function label(int $index): ?string
    {
        return $this->steps[$index - 1]['label'] ?? null;
    }

    /** @return list<mixed> every middle step's payload, in order */
    public function payloads(): array
    {
        return array_column($this->steps, 'payload');
    }
}
