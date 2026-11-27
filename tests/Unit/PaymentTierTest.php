<?php

namespace Tests\Unit;

use App\Enums\PaymentTier;
use Tests\TestCase;

class PaymentTierTest extends TestCase
{
    public function test_every_tier_carries_its_own_copy(): void
    {
        foreach (PaymentTier::cases() as $tier) {
            $this->assertNotSame('', trim($tier->label()));
            $this->assertNotSame('', trim($tier->shortLabel()));
            $this->assertStringStartsWith('text-', $tier->textClass());
        }
    }

    public function test_no_two_tiers_share_a_label(): void
    {
        $labels = array_map(fn (PaymentTier $t) => $t->label(), PaymentTier::cases());

        $this->assertCount(count(PaymentTier::cases()), array_unique($labels));
    }

    public function test_only_the_income_tiers_are_funded(): void
    {
        // Savings is deliberately not funded(): it is paid out of a balance, and
        // a balance runs out. Everything that recommends a payment level filters
        // on this, which is what keeps the tool from telling anyone to spend
        // their savings.
        $this->assertTrue(PaymentTier::DebtBudget->funded());
        $this->assertTrue(PaymentTier::Unallocated->funded());
        $this->assertFalse(PaymentTier::SavingsPastTarget->funded());
        $this->assertFalse(PaymentTier::SavingsInGoals->funded());
        $this->assertFalse(PaymentTier::Unfunded->funded());
    }

    public function test_splitting_savings_did_not_move_the_funded_boundary(): void
    {
        // The split adds a better savings tier; it does not promote one into
        // funded(). If it ever did, OfferAnalyzer's best-affordable-move would
        // start recommending a drawdown, which is the one instruction the
        // debt-savings contact rule requires be withheld.
        foreach (PaymentTier::cases() as $tier) {
            if ($tier->fromSavings()) {
                $this->assertFalse($tier->funded(), $tier->value.' must not be funded');
            }
        }

        $this->assertTrue(PaymentTier::SavingsPastTarget->fromSavings());
        $this->assertTrue(PaymentTier::SavingsInGoals->fromSavings());
        $this->assertFalse(PaymentTier::Unallocated->fromSavings());
        $this->assertFalse(PaymentTier::Unfunded->fromSavings());
    }

    public function test_the_rank_orders_the_tiers_worst_last(): void
    {
        // PaymentAxis::zones() ratchets on this, so a tier declared out of
        // order would let the funding band step back up and stripe.
        $ranks = array_map(fn (PaymentTier $t) => $t->rank(), PaymentTier::cases());

        $sorted = $ranks;
        sort($sorted);

        $this->assertSame($sorted, $ranks, 'cases must be declared best to worst');
        $this->assertSame(count(PaymentTier::cases()), count(array_unique($ranks)));
    }
}
