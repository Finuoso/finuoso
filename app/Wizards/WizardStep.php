<?php

namespace App\Wizards;

/**
 * Where a guided flow currently is. Always obtained from a WizardSequence, so
 * its index is already clamped.
 */
final readonly class WizardStep
{
    public function __construct(private WizardSequence $sequence, public int $index) {}

    public function isIntro(): bool
    {
        return $this->index === 0;
    }

    public function isReview(): bool
    {
        return $this->index === $this->sequence->last();
    }

    /** What this middle step is about, or null on the intro and the review. */
    public function payload(): mixed
    {
        return $this->sequence->payload($this->index);
    }

    public function next(): self
    {
        return $this->sequence->at($this->index + 1);
    }

    public function previous(): self
    {
        return $this->sequence->at($this->index - 1);
    }

    /**
     * "Step 2 of 7" — one-based and counting every screen including the intro
     * and the review, because that is what the reader is actually clicking
     * through. Counting only the middle steps would make the progress bar reach
     * the end one screen before the flow does.
     */
    public function number(): int
    {
        return $this->index + 1;
    }

    public function total(): int
    {
        return $this->sequence->last() + 1;
    }

    public function percent(): int
    {
        return (int) round($this->number() / $this->total() * 100);
    }

    /** What the Next button says, so no view has to know what comes after this. */
    public function nextLabel(): string
    {
        $next = $this->next();

        if ($next->isReview()) {
            return 'Review';
        }

        return 'Next: '.($this->sequence->label($next->index) ?? 'next');
    }
}
