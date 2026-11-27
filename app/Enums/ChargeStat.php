<?php

namespace App\Enums;

/**
 * Which claim a charge forecast makes about a card's recent months.
 *
 * Two answers, both honest, and the user picks — because on real card
 * spending they routinely disagree by a factor of two and there is no
 * general rule for which is right.
 *
 * A median describes a *typical* month: it discards the one January the
 * user bought a laptop, which is what someone asking "what does this card
 * normally cost me?" means. A mean describes a *year*: it keeps that
 * laptop, because a card that sees one big purchase every six months
 * really is more expensive than its quiet months suggest, and a plan
 * built on the quiet ones runs short.
 *
 * The modal draws the month strip beside both figures, so the shape of
 * the spending is the argument for choosing between them rather than
 * this copy being it. Which one produced a stored figure is kept in the
 * derivation so re-opening can show the same claim rather than silently
 * re-deciding.
 */
enum ChargeStat: string
{
    case Median = 'median';

    case Mean = 'mean';

    public function label(): string
    {
        return match ($this) {
            self::Median => 'Typical month',
            self::Mean => 'Average month',
        };
    }

    /** What this claim means, for the line under the figure. */
    public function blurb(): string
    {
        return match ($this) {
            self::Median => 'The middle month, so one unusual month does not set your plan.',
            self::Mean => 'Every month averaged, so occasional big purchases stay in the figure.',
        };
    }

    /**
     * The figure this claim makes about a set of complete months.
     *
     * @param  list<float>  $values
     */
    public function of(array $values): float
    {
        if ($values === []) {
            return 0.0;
        }

        sort($values);
        $count = count($values);

        return round(match ($this) {
            self::Mean => array_sum($values) / $count,
            // Even counts average the two middle months rather than picking
            // one, so the answer does not jump on the arbitrary choice of
            // which side to favor when the window length is even — and the
            // default window is six.
            self::Median => $count % 2 === 1
                ? $values[intdiv($count, 2)]
                : ($values[$count / 2 - 1] + $values[$count / 2]) / 2,
        }, 2);
    }
}
