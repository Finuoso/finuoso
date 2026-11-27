<?php

namespace App\Enums;

/**
 * Where someone stands relative to their own retirement date, in three steps.
 *
 * This exists because the same page has to answer two different questions. Money
 * going in is the whole story while there are decades left; money coming out is
 * the whole story once there are none. Asking a page to serve both at equal
 * weight makes it serve neither, and forking it into two screens makes one
 * trajectory look like two.
 *
 * So the stage changes *emphasis*, never structure: the Overview keeps the same
 * chart, the same two sliders and the same cards in the same order, and the
 * stage decides which figure leads and which slider is foregrounded. That is a
 * deliberately weaker mechanism than a mode switch, and it is what stops the
 * page having a second layout nobody tests.
 *
 * Derived from RetirementProjector::monthsToRetirement() and nowhere else — the
 * retirement date already has one derivation that the insurance needs analysis
 * shares, and a second one is how the two come to disagree about the same
 * birthday.
 */
enum LifeStage: string
{
    case Accumulating = 'accumulating';

    case Approaching = 'approaching';

    case Retired = 'retired';

    /**
     * Five years is the boundary because that is roughly where the questions
     * change hands. Further out than that and a bad year is recoverable by
     * carrying on; inside it, the balance on the day matters more than the
     * contribution, which is exactly when the spend slider stops being
     * hypothetical.
     */
    public const APPROACHING_MONTHS = 60;

    public static function fromMonths(int $monthsToRetirement): self
    {
        return match (true) {
            $monthsToRetirement <= 0 => self::Retired,
            $monthsToRetirement <= self::APPROACHING_MONTHS => self::Approaching,
            default => self::Accumulating,
        };
    }

    public function label(): string
    {
        return match ($this) {
            self::Accumulating => 'Building up',
            self::Approaching => 'Approaching retirement',
            self::Retired => 'In retirement',
        };
    }

    public function description(): string
    {
        return match ($this) {
            self::Accumulating => 'Years of contributions still ahead. What you put in matters more than what you will take out.',
            self::Approaching => 'Close enough that the balance on the day matters as much as the contributions still to come.',
            self::Retired => 'Drawing on what you built. The question is how long it lasts, not how fast it grows.',
        };
    }

    /**
     * Whether the page leads with the drawdown half — the depletion year and
     * how long the money lasts — rather than with the pot against its target.
     */
    public function leadsWithDrawdown(): bool
    {
        return $this === self::Retired;
    }

    /**
     * Whether contributions are still a live lever. False in retirement, where
     * the contribution slider is shown but no longer foregrounded: someone who
     * has retired may still be paying into something, so it is never removed.
     */
    public function contributing(): bool
    {
        return $this !== self::Retired;
    }
}
