<?php

namespace App\DebtPlanning;

use Illuminate\Support\Number;

/**
 * Who is paid what once part of a balance has moved: what each old card keeps,
 * what the new card takes, and how the two together compare with today.
 *
 * One object because two surfaces say it, the plan card and the Apply step, and
 * a reader checks the second against the first. The browser's running total in
 * the move form (syncTransferPayments() in debt-advisor.js) is its twin.
 *
 * **Every figure is a floor, and the sentence says "at least".** A plan's
 * monthly amount puts whatever is over the minimums where its payoff order
 * says, so calling these *the* payments would promise a split the simulation
 * does not make.
 */
final class TransferPayments
{
    /**
     * @param  list<array{id: int, name: string, from: float, to: float}>  $sources  `to` is 0 on a card that moved whole
     * @param  list<array{id: int, name: string, payment: float}>  $cards
     */
    public function __construct(
        public readonly array $sources,
        public readonly array $cards,
    ) {}

    public function before(): float
    {
        return round(array_sum(array_column($this->sources, 'from')), 2);
    }

    public function together(): float
    {
        return round(
            array_sum(array_column($this->sources, 'to')) + array_sum(array_column($this->cards, 'payment')),
            2,
        );
    }

    /** "the same as today", or how far from it. */
    public function compared(): string
    {
        $change = round($this->together() - $this->before(), 2);

        return $change === 0.0
            ? 'the same as today'
            : Number::currency(abs($change)).($change > 0 ? ' more' : ' less').' than today';
    }

    public function sentence(): string
    {
        $parts = [
            ...array_map(
                fn (array $s) => Number::currency($s['to']).' stays on '.$s['name'],
                array_values(array_filter($this->sources, fn (array $s) => $s['to'] > 0)),
            ),
            ...array_map(fn (array $c) => Number::currency($c['payment']).' goes to '.$c['name'], $this->cards),
        ];
        // The first figure carries the unit for the rest.
        $parts[0] = preg_replace('/ (stays on|goes to) /', ' a month $1 ', $parts[0], 1);
        $last = array_pop($parts);

        return sprintf(
            'At least %s. Together %s a month, %s.',
            $parts === [] ? $last : implode(', ', $parts).' and '.$last,
            Number::currency($this->together()),
            $this->compared(),
        );
    }
}
