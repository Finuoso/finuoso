<?php

namespace App\Support;

/**
 * Which sign convention a tracking-worksheet CSV is written in — judged
 * separately for Cash Out/Transfer and for Cash In, because the two sections
 * of one file can each be written by a different tool, or by the same tool
 * under two different conventions (an export that signs money out negative
 * and income positive is the common case; one that inverts income instead,
 * or both, is no less real for being rarer).
 *
 * A worksheet amount is signed and a negative is a *credit* (the credit rule in
 * docs/tracking-worksheet-rules.md), which is what makes the wrong convention
 * dangerous rather than merely wrong: a file exported from a tool that signs
 * money out as negative imports with no error, no unparseable cell and nothing
 * red — just a year of spending recorded as a year of refunds. So the file is
 * asked what convention it is in, and the answer drives the flip. Both
 * sections get the same treatment now — see App\Services\TrackingCsvService::
 * applyFlip(), which used to exempt Income categorically, on the mistaken
 * premise that only Cash Out ever needs correcting. A flip is a straight
 * negation, not an abs(): it is exactly as safe on Income as it already was on
 * Cash Out, since a genuine credit inside an inverted file negates the other
 * way and comes out a credit still.
 *
 * Advisory in the same sense HistoryPlausibilityService is: it never blocks a
 * commit, and the figures it moves are all on screen before anything is
 * written. That is what licenses a heuristic this loose.
 *
 * Counted over the file's *own* values, before any flip, and only over cells
 * that parsed to something non-zero on a row whose category resolved — a zero
 * carries no sign and an unresolved row has no cash flow to judge it by.
 */
final readonly class TrackingSignCensus
{
    /**
     * Below this many signed cells — Cash Out/Transfer or Cash In, judged
     * separately — that section has not said enough to be read as anything.
     * Two genuine refunds in a short file is a real thing and must not be
     * mistaken for a convention.
     */
    public const MIN_SAMPLE = 4;

    public function __construct(
        public int $outflowSigned = 0,
        public int $outflowNegative = 0,
        public int $incomeSigned = 0,
        public int $incomeNegative = 0,
    ) {}

    /**
     * The file puts the minus on money out — an export from a tool that signs
     * income positive and expense negative. Its Cash Out and Transfer rows
     * want flipping.
     */
    public function readsAsMoneyOutNegative(): bool
    {
        return $this->outflowDecisive() && $this->outflowNegative * 2 > $this->outflowSigned;
    }

    /**
     * The file already uses the worksheet's signs under Cash Out/Transfer.
     * Only interesting when that section's flip is *on*, where it means the
     * user has turned correct figures into credits.
     */
    public function readsAsWorksheetSigned(): bool
    {
        return $this->outflowDecisive() && $this->outflowNegative * 2 < $this->outflowSigned;
    }

    /**
     * The mirror case under Cash In: a decisive majority of Income cells
     * negative, which is how a tool that inverts *its* income sign reads.
     */
    public function readsAsIncomeNegative(): bool
    {
        return $this->incomeDecisive() && $this->incomeNegative * 2 > $this->incomeSigned;
    }

    /**
     * The file already uses the worksheet's signs under Cash In. Only
     * interesting when that section's flip is *on*.
     */
    public function readsAsIncomeWorksheetSigned(): bool
    {
        return $this->incomeDecisive() && $this->incomeNegative * 2 < $this->incomeSigned;
    }

    public function outflowPositive(): int
    {
        return $this->outflowSigned - $this->outflowNegative;
    }

    public function incomePositive(): int
    {
        return $this->incomeSigned - $this->incomeNegative;
    }

    /**
     * Both pairs of verdicts are strict majorities, so an exact half-and-half
     * split answers neither and the page says nothing. A section that divides
     * evenly has not stated a convention, and guessing at one is how an
     * advisory becomes noise.
     */
    private function outflowDecisive(): bool
    {
        return $this->outflowSigned >= self::MIN_SAMPLE;
    }

    private function incomeDecisive(): bool
    {
        return $this->incomeSigned >= self::MIN_SAMPLE;
    }
}
