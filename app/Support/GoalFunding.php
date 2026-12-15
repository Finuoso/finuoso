<?php

namespace App\Support;

use Illuminate\Support\Number;

/**
 * One goal's budget line against what the goals it funds need each month,
 * as GoalBudgetReconciler works it out, with the sentence that says so.
 *
 * The copy lives here rather than in either view, so the goal card and the
 * dashboard spotlight cannot word one gap two ways.
 *
 * `needed` is what the goals on the line need together (GoalPace), because
 * one "Transfer to Savings" line routinely funds two goals and the question
 * is whether the *line* covers them; `others` names the rest of those. A goal
 * on the line with no monthly figure (an ongoing goal, a funded one) is named
 * in `unpriced` instead: nobody can say how much of the line it takes, so
 * while there is one the shortfall is a floor.
 */
final class GoalFunding
{
    /**
     * Below a dollar a month is rounding, not a gap: budget lines are typed in
     * round dollars and a pace comes out in cents, so a line will almost never
     * match one to the cent.
     */
    public const MIN_SHORTFALL = 1.00;

    /**
     * @param  list<string>  $others  other goals on the line with a monthly figure
     * @param  list<string>  $unpriced  goals on the line without one
     */
    public function __construct(
        public readonly string $line,
        public readonly int $year,
        public readonly float $budgeted,
        public readonly ?float $goalNeeds,
        public readonly float $needed,
        public readonly array $others,
        public readonly array $unpriced,
    ) {}

    public function shortfall(): float
    {
        return round(max(0.0, $this->needed - $this->budgeted), 2);
    }

    /** Short only for a goal that has a monthly figure to be short of. */
    public function isShort(): bool
    {
        return $this->goalNeeds !== null && $this->shortfall() >= self::MIN_SHORTFALL;
    }

    /**
     * @param  int  $precision  2 on the savings page; 0 on the dashboard, where
     *                          every figure is whole dollars (the widget fit rule)
     */
    public function sentence(int $precision = 2): string
    {
        $money = fn (float $amount) => Number::currency($amount, precision: $precision);

        $budgeted = $this->budgeted > 0
            ? sprintf('Your %d budget puts %s a month into %s', $this->year, $money($this->budgeted), $this->line)
            : sprintf('%s has nothing budgeted in %d', $this->line, $this->year);

        if ($this->goalNeeds === null) {
            return $budgeted.'.';
        }

        $alsoFunds = $this->unpriced === [] ? '' : sprintf(
            ' It also pays into %s, which %s no monthly figure to count.',
            $this->join($this->unpriced),
            count($this->unpriced) === 1 ? 'has' : 'have',
        );

        $who = $this->others === []
            ? 'this goal needs'
            : 'this goal and '.$this->join($this->others).' need between them';

        if (! $this->isShort()) {
            return sprintf('%s, which covers the %s %s.%s', $budgeted, $money($this->needed), $who, $alsoFunds);
        }

        return sprintf(
            '%s, %s%s a month short of the %s %s.%s',
            $budgeted,
            $this->unpriced === [] ? '' : 'at least ',
            $money($this->shortfall()),
            $money($this->needed),
            $who,
            $alsoFunds,
        );
    }

    /** The dashboard's narrow form: the gap alone, in whole dollars. */
    public function compact(): string
    {
        return sprintf(
            '%s budgets %s/mo, %s%s short',
            $this->line,
            Number::currency($this->budgeted, precision: 0),
            $this->unpriced === [] ? '' : 'at least ',
            Number::currency($this->shortfall(), precision: 0),
        );
    }

    /** @param  list<string>  $names */
    private function join(array $names): string
    {
        return collect($names)->join(', ', ' and ');
    }
}
