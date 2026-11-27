<?php

namespace App\Insurance;

use App\Enums\InsuranceLineItemKind;

/**
 * Where the guided needs-analysis setup currently is.
 *
 * The five middle steps are **derived from InsuranceLineItemKind::cases()**
 * rather than enumerated here, which is the point of this class: the wizard's
 * shape follows the model's, so a sixth kind would grow a sixth step with no
 * edit to this file and no view holding a list that could fall behind.
 *
 * Steps are addressed by a plain integer index — 0 is the intro, 1..n are the
 * kinds in enum order, n+1 is the review. An index is what a posted hidden field
 * can carry safely, and out-of-range simply clamps rather than 404s: a reader
 * who double-submits Back off the front of the flow should land on the intro,
 * not on an error page.
 */
final readonly class NeedsWizardStep
{
    private function __construct(public int $index) {}

    public static function at(int $index): self
    {
        return new self(max(0, min($index, self::last())));
    }

    public static function first(): self
    {
        return new self(0);
    }

    /** @return list<InsuranceLineItemKind> */
    public static function kinds(): array
    {
        return InsuranceLineItemKind::cases();
    }

    public static function last(): int
    {
        return count(self::kinds()) + 1;
    }

    public function isIntro(): bool
    {
        return $this->index === 0;
    }

    public function isReview(): bool
    {
        return $this->index === self::last();
    }

    /** The kind this step collects, or null on the intro and the review. */
    public function kind(): ?InsuranceLineItemKind
    {
        return self::kinds()[$this->index - 1] ?? null;
    }

    public function next(): self
    {
        return self::at($this->index + 1);
    }

    public function previous(): self
    {
        return self::at($this->index - 1);
    }

    /**
     * "Step 2 of 7" — one-based and counting every screen including the intro
     * and the review, because that is what the reader is actually clicking
     * through. Counting only the kind steps would make the progress bar reach
     * the end one screen before the flow does.
     */
    public function number(): int
    {
        return $this->index + 1;
    }

    public function total(): int
    {
        return self::last() + 1;
    }

    public function percent(): int
    {
        return (int) round($this->number() / $this->total() * 100);
    }

    /**
     * What the Next button says, so no view has to know what comes after this.
     *
     * `sectionHeading()` is the right source — it is the plural the step's own
     * header uses, so the button names the screen it leads to — but its
     * parenthetical exists to explain the *counting* on a grid section row
     * ("Liabilities (balance owed that year)"), and dragged onto a button it
     * makes for a very long label saying nothing the next screen will not.
     */
    public function nextLabel(): string
    {
        $next = $this->next();

        if ($next->isReview()) {
            return 'Review';
        }

        $heading = $next->kind()?->sectionHeading() ?? 'next';

        return 'Next: '.mb_strtolower(trim(preg_replace('/\s*\(.*$/', '', $heading) ?? $heading));
    }
}
