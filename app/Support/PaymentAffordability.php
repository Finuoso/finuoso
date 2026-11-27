<?php

namespace App\Support;

use App\Enums\PaymentTier;

/**
 * Whether the payment a verdict is about to recommend can actually be made.
 *
 * Three fields and nothing else, so TransferOfferVerdict never learns what a
 * budget category or a savings goal is. The verdict's job is comparing two
 * courses; this is the one fact from outside that changes how it says so.
 *
 * `blind` is not the same as unaffordable. It means the budget has nothing to
 * say either way, and a verdict handed a blind affordability must produce
 * exactly the copy it produced before this class existed — that equivalence is
 * asserted directly in TransferOfferVerdictTest rather than against a literal,
 * so the two can never quietly drift apart.
 */
final readonly class PaymentAffordability
{
    public function __construct(
        /** The tier of the *higher* payment — the one "pay more" would ask for. */
        public PaymentTier $tier,
        /** How much of that payment is above what income covers. */
        public float $overBudget,
        /** True when no budget figure exists to judge against. */
        public bool $blind,
    ) {}

    public static function blind(): self
    {
        return new self(PaymentTier::DebtBudget, 0.0, true);
    }

    public static function of(PaymentCapacity $capacity, float $payment, ?int $months): self
    {
        if ($capacity->blind()) {
            return self::blind();
        }

        return new self($capacity->tierAt($payment, $months), $capacity->drawAt($payment), false);
    }

    /** Whether the copy should be qualified at all. */
    public function qualifies(): bool
    {
        return ! $this->blind && ! $this->tier->funded();
    }
}
