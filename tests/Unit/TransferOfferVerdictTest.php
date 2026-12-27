<?php

namespace Tests\Unit;

use App\Enums\OfferKind;
use App\Enums\PaymentTier;
use App\Support\PaymentAffordability;
use App\Support\TransferOfferVerdict;
use Tests\TestCase;

class TransferOfferVerdictTest extends TestCase
{
    /** Paying more ($900) beats transferring ($1,034), which beats staying ($1,399). */
    private function payingMoreWins(?PaymentAffordability $affordability = null): TransferOfferVerdict
    {
        return TransferOfferVerdict::make(1399.35, 1034.05, 900.0, 880.0, 300.0, 0.0, $affordability);
    }

    private function affordability(PaymentTier $tier, float $overBudget = 135.0): PaymentAffordability
    {
        return new PaymentAffordability($tier, $overBudget, false);
    }

    public function test_a_blind_affordability_says_exactly_what_no_affordability_says(): void
    {
        // Asserted against each other rather than against a literal, so the
        // qualified and unqualified copy cannot quietly drift apart. Every
        // pinned verdict assertion in TransferAnalyzerTest belongs to a user
        // with no budget, so this equality is what keeps them passing.
        $unqualified = $this->payingMoreWins();
        $blind = $this->payingMoreWins(PaymentAffordability::blind());

        $this->assertSame($unqualified->tone, $blind->tone);
        $this->assertSame($unqualified->headline, $blind->headline);
        $this->assertSame($unqualified->detail, $blind->detail);
    }

    public function test_a_fundable_higher_payment_is_not_qualified_either(): void
    {
        foreach ([PaymentTier::DebtBudget, PaymentTier::Unallocated] as $tier) {
            $verdict = $this->payingMoreWins($this->affordability($tier, 0.0));

            $this->assertSame($this->payingMoreWins()->detail, $verdict->detail);
        }
    }

    public function test_a_savings_funded_payment_keeps_the_advice_and_names_the_drawdown(): void
    {
        $verdict = $this->payingMoreWins($this->affordability(PaymentTier::SavingsInGoals, 180.0));

        $this->assertSame('Paying more beats taking this offer.', $verdict->headline);
        $this->assertStringContainsString('above what your budget covers', $verdict->detail);
        $this->assertStringContainsString('$180.00/mo', $verdict->detail);
        $this->assertStringContainsString('out of savings', $verdict->detail);
    }

    public function test_an_unfundable_payment_changes_the_headline(): void
    {
        // The reported defect: telling someone to pay $525 when their budget
        // reaches $390 is arithmetically right and practically useless.
        $verdict = $this->payingMoreWins($this->affordability(PaymentTier::Unfunded, 135.0));

        $this->assertSame(
            'Paying more would beat this offer — but nothing here would fund that payment.',
            $verdict->headline,
        );
        $this->assertStringContainsString('$135.00/mo beyond', $verdict->detail);
        $this->assertStringContainsString('best move you can actually fund is below', $verdict->detail);
    }

    public function test_an_unfundable_payment_drops_the_edges_back_ahead_clause(): void
    {
        // That clause describes what happens at a payment the reader cannot
        // make, so it is noise here rather than the honesty it is elsewhere.
        $this->assertStringNotContainsString(
            'edge back ahead',
            $this->payingMoreWins($this->affordability(PaymentTier::Unfunded))->detail,
        );
        $this->assertStringContainsString(
            'edge back ahead',
            $this->payingMoreWins()->detail,
        );
    }

    public function test_it_still_names_the_loss_when_the_offer_is_actively_worse(): void
    {
        // Staying ($900) is cheaper than transferring ($1,034) even at today's
        // payment, so the offer loses outright — and that must survive the
        // affordability qualification, in both forms of it.
        $worse = fn (?PaymentAffordability $a) => TransferOfferVerdict::make(900.0, 1034.05, 800.0, 880.0, 300.0, 0.0, $a);

        foreach ([null, $this->affordability(PaymentTier::Unfunded), $this->affordability(PaymentTier::SavingsPastTarget)] as $a) {
            $this->assertStringContainsString('actively worse', $worse($a)->detail);
            $this->assertSame('danger', $worse($a)->tone);
        }
    }

    public function test_deferred_interest_still_outranks_an_unfunded_payment(): void
    {
        // Branch order is load-bearing and affordability does not reorder it.
        // Interest that is only postponed is a fact about the product; an
        // unaffordable payment is a fact about the reader, and the product one
        // comes first.
        $verdict = TransferOfferVerdict::make(
            1399.35, 1034.05, 900.0, 880.0, 300.0, 812.0,
            $this->affordability(PaymentTier::Unfunded),
        );

        $this->assertStringContainsString('defers interest rather than waiving it', $verdict->headline);
    }

    public function test_a_never_paid_off_side_still_outranks_everything(): void
    {
        $verdict = TransferOfferVerdict::make(
            null, 1034.05, 900.0, 880.0, 300.0, 0.0,
            $this->affordability(PaymentTier::Unfunded),
        );

        $this->assertSame('One of these never gets paid off.', $verdict->headline);
    }

    public function test_an_offer_needing_more_than_today_names_the_payment_it_was_read_at(): void
    {
        $verdict = TransferOfferVerdict::make(
            2410.70, 429.17, null, null, 180.0, 0.0,
            leastPayment: 565.0, currentPayment: 310.0,
        );

        $this->assertSame('This transfer is worth taking at $565.00/mo — it saves $1,981.53.', $verdict->headline);
        $this->assertStringContainsString('at least $565.00/mo, $255.00 more than you pay now', $verdict->detail);

        $worse = TransferOfferVerdict::make(429.17, 2410.70, null, null, 180.0, 0.0, leastPayment: 565.0);
        $this->assertSame('This transfer costs you $1,981.53 at $565.00/mo.', $worse->headline);
    }

    public function test_the_offer_kind_only_changes_the_nouns(): void
    {
        $transfer = TransferOfferVerdict::make(1399.35, 1034.05, null, null, 300.0, 0.0);
        $loan = TransferOfferVerdict::make(
            1399.35, 1034.05, null, null, 300.0, 0.0, null, OfferKind::ConsolidationLoan,
        );

        $this->assertSame('This transfer is worth taking — it saves $365.30.', $transfer->headline);
        $this->assertSame('This loan is worth taking — it saves $365.30.', $loan->headline);
        $this->assertSame($transfer->tone, $loan->tone);
    }

    public function test_a_loan_is_caveated_on_re_borrowing_rather_than_on_a_promo_rate(): void
    {
        // A loan has no promotional cliff; its failure mode is the card being
        // used again once the loan clears it.
        $loan = TransferOfferVerdict::make(
            1399.35, 1034.05, null, null, 300.0, 0.0, null, OfferKind::ConsolidationLoan,
        );

        $this->assertStringContainsString('borrowing on it again', $loan->detail);
        $this->assertStringNotContainsString('promotion', $loan->detail);
    }

    public function test_the_fee_in_months_of_interest_is_null_when_nothing_accrues(): void
    {
        $this->assertNull(TransferOfferVerdict::feeInMonthsOfInterest(6000, 0, 300));
        $this->assertEqualsWithDelta(5.8, TransferOfferVerdict::feeInMonthsOfInterest(6000, 10.4, 300), 0.05);
    }
}
