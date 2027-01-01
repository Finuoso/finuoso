<?php

namespace App\Support;

/**
 * What a savings goal set up to clear a promotional card will have for it on
 * the day the rate ends: what it holds now, plus what its budget line adds by
 * then. Carried on the debt (DebtAccount::$promoGoal) so the payoff engine
 * stays query-free; PromoGoals is the only thing that builds one.
 */
final readonly class PromoGoal
{
    /**
     * @param  string  $name  the goal, or the goals joined, as the page names them
     * @param  float  $held  saved for this card today
     * @param  float  $monthly  what the budget adds each month
     * @param  float  $amount  what there will be for this card by the deadline
     * @param  bool  $covers  whether that, beside the card's regular payment, clears it
     */
    public function __construct(
        public string $name,
        public float $held,
        public float $monthly,
        public float $amount,
        public bool $covers,
    ) {}
}
