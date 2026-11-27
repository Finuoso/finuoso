<?php

namespace App\Enums;

/**
 * How a milestone says *when*.
 *
 * Three anchors rather than a bare year, and the third is the reason the other
 * two are not enough. A strategy may move `retirement_age`, and each series on
 * the chart already carries its own `retirement_offset` because of it — so
 * "shift to bonds when I retire" has to move with the course that says when
 * that is. Pinning it to a calendar year would silently mean something
 * different on every strategy that retires early.
 *
 * `Age` is the everyday spelling and the one most milestones use. `Year` is for
 * the events that are genuinely calendar facts — a house sale, a child's last
 * tuition bill — which do not move because the reader changed their mind about
 * retiring at 62.
 */
enum MilestoneAnchor: string
{
    case Age = 'age';
    case Year = 'year';
    case Retirement = 'retirement';

    public function label(): string
    {
        return match ($this) {
            self::Age => 'At age',
            self::Year => 'In year',
            self::Retirement => 'Relative to retirement',
        };
    }

    /** What the offset means for this anchor, for a form's help text. */
    public function offsetLabel(): string
    {
        return match ($this) {
            self::Age => 'Age',
            self::Year => 'Year',
            self::Retirement => 'Years after retiring (negative for before)',
        };
    }

    /**
     * This anchor and offset as a when-clause — "at age 60", "in 2038".
     *
     * The one place a date is put into words. A milestone handler describes
     * only *what* changes and never sees the anchor, so both the row's own
     * label and a handler that carries a second date of its own (an income
     * stream that ends) come through here and cannot drift apart.
     */
    public function describe(int $offset, bool $capitalize = false): string
    {
        $text = match ($this) {
            self::Age => 'at age '.$offset,
            self::Year => 'in '.$offset,
            self::Retirement => match (true) {
                $offset === 0 => 'at retirement',
                $offset === 1 => '1 year after retiring',
                $offset === -1 => '1 year before retiring',
                $offset > 0 => $offset.' years after retiring',
                default => abs($offset).' years before retiring',
            },
        };

        return $capitalize ? ucfirst($text) : $text;
    }

    /** The validation bounds for this anchor's offset. */
    public function bounds(): array
    {
        return match ($this) {
            self::Age => ['min' => 0, 'max' => 120],
            self::Year => ['min' => 1900, 'max' => 2200],
            self::Retirement => ['min' => -60, 'max' => 60],
        };
    }
}
