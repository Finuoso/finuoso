<?php

namespace Tests\Unit;

use App\Enums\SavingsVersusDebtVerdict;
use App\Models\DebtAccount;
use App\Models\User;
use App\Support\SavingsVersusDebt;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Tests\TestCase;

/**
 * The gate on GoalTargetSource::DebtBalances.
 *
 * The source invites the reader to hold cash beside a debt, which is the thing
 * HighAprVersusSavingsRule warns about — so the verdict is what stops the app
 * arguing with itself, and these are the cases it has to get right. See
 * App\Support\SavingsVersusDebt and the derived-target rule in
 * docs/savings-goal-rules.md.
 */
class SavingsVersusDebtTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    private Carbon $today;

    protected function setUp(): void
    {
        parent::setUp();
        $this->user = User::factory()->create();
        $this->today = Carbon::parse('2026-09-08');
    }

    /** @param array<string, mixed> $attributes */
    private function debt(array $attributes): DebtAccount
    {
        return DebtAccount::factory()->for($this->user)->create($attributes);
    }

    public function test_no_debts_says_nothing(): void
    {
        $this->assertNull(SavingsVersusDebt::forDebts(collect(), $this->today));
    }

    public function test_an_ordinary_rate_is_adverse(): void
    {
        $verdict = SavingsVersusDebt::forDebts(
            collect([$this->debt(['name' => 'Visa', 'balance' => 10000, 'apr_pct' => 22])]),
            $this->today,
        );

        $this->assertNotNull($verdict);
        $this->assertSame(SavingsVersusDebtVerdict::Adverse, $verdict->verdict);
        $this->assertStringContainsString('Visa', $verdict->text);
        $this->assertStringContainsString('22%', $verdict->text);
        // 10,000 × (22 − 3)% = 1,900 a year given up to hold it as cash.
        $this->assertStringContainsString('$1,900', $verdict->text);
        $this->assertNull($verdict->promoEndsOn);
    }

    /**
     * The costliest debt is the one named, not the first or the largest — it is
     * the one that makes the case, and quoting a cheaper one would understate it.
     */
    public function test_the_costliest_debt_is_the_one_named(): void
    {
        $verdict = SavingsVersusDebt::forDebts(collect([
            $this->debt(['name' => 'Car Loan', 'balance' => 30000, 'apr_pct' => 6]),
            $this->debt(['name' => 'Store Card', 'balance' => 2000, 'apr_pct' => 27]),
        ]), $this->today);

        $this->assertSame(SavingsVersusDebtVerdict::Adverse, $verdict->verdict);
        $this->assertStringContainsString('Store Card', $verdict->text);
        $this->assertStringNotContainsString('Car Loan', $verdict->text);
        // The pronoun agrees with itself across the sentence: "beside them …
        // paying them down", never one of each.
        $this->assertStringContainsString('beside them rather than paying them down', $verdict->text);
    }

    public function test_the_singular_sentence_keeps_its_own_pronoun(): void
    {
        $verdict = SavingsVersusDebt::forDebts(
            collect([$this->debt(['name' => 'Visa', 'balance' => 10000, 'apr_pct' => 22])]),
            $this->today,
        );

        $this->assertStringContainsString('beside it rather than paying it down', $verdict->text);
    }

    /**
     * A 0% card in the selection contributes nothing to the cost; it must not
     * *offset* an expensive one, which netting the spreads would let it do.
     */
    public function test_a_free_balance_does_not_offset_an_expensive_one(): void
    {
        $verdict = SavingsVersusDebt::forDebts(collect([
            $this->debt(['name' => 'Visa', 'balance' => 10000, 'apr_pct' => 23]),
            $this->debt([
                'name' => 'Promo Card', 'balance' => 50000, 'apr_pct' => 25,
                'promo_apr_pct' => 0, 'promo_ends_on' => '2027-06-01',
            ]),
        ]), $this->today);

        $this->assertSame(SavingsVersusDebtVerdict::Adverse, $verdict->verdict);
        // Only the Visa contributes: 10,000 × 20% = 2,000. A netted figure would
        // have gone deeply negative on the promo card's 50,000 at −3%.
        $this->assertStringContainsString('$2,000', $verdict->text);
    }

    public function test_an_unexpired_promo_below_the_cash_rate_is_favorable(): void
    {
        $verdict = SavingsVersusDebt::forDebts(collect([
            $this->debt([
                'name' => 'Promo Card', 'balance' => 4000, 'apr_pct' => 26,
                'promo_apr_pct' => 0, 'promo_ends_on' => '2027-03-15',
            ]),
        ]), $this->today);

        $this->assertSame(SavingsVersusDebtVerdict::Favorable, $verdict->verdict);
        $this->assertSame('2027-03-15', $verdict->promoEndsOn->toDateString());
        $this->assertStringContainsString('Mar 15, 2027', $verdict->text);
        $this->assertStringContainsString('cheaper move', $verdict->text);
    }

    /**
     * The earliest end date is the operative one: the goal has to be funded
     * before the first rate steps up, not the last.
     */
    public function test_the_earliest_promo_end_is_the_one_carried(): void
    {
        $verdict = SavingsVersusDebt::forDebts(collect([
            $this->debt([
                'balance' => 1000, 'apr_pct' => 25,
                'promo_apr_pct' => 0, 'promo_ends_on' => '2028-01-01',
            ]),
            $this->debt([
                'balance' => 2000, 'apr_pct' => 25,
                'promo_apr_pct' => 1.5, 'promo_ends_on' => '2027-02-01',
            ]),
        ]), $this->today);

        $this->assertSame(SavingsVersusDebtVerdict::Favorable, $verdict->verdict);
        $this->assertSame('2027-02-01', $verdict->promoEndsOn->toDateString());
    }

    /**
     * An expired promo reads at the go-to rate, which is the whole reason the
     * verdict is taken of currentApr() rather than promo_apr_pct.
     */
    public function test_an_expired_promo_reads_at_the_go_to_rate(): void
    {
        $verdict = SavingsVersusDebt::forDebts(collect([
            $this->debt([
                'name' => 'Lapsed Card', 'balance' => 5000, 'apr_pct' => 24,
                'promo_apr_pct' => 0, 'promo_ends_on' => '2026-01-01',
            ]),
        ]), $this->today);

        $this->assertSame(SavingsVersusDebtVerdict::Adverse, $verdict->verdict);
        $this->assertStringContainsString('24%', $verdict->text);
    }

    public function test_deferred_interest_earns_its_own_sentence(): void
    {
        $verdict = SavingsVersusDebt::forDebts(collect([
            $this->debt([
                'balance' => 3000, 'apr_pct' => 29.99,
                'promo_apr_pct' => 0, 'promo_ends_on' => '2027-05-01',
                'deferred_interest' => true,
            ]),
        ]), $this->today);

        $this->assertSame(SavingsVersusDebtVerdict::Favorable, $verdict->verdict);
        $this->assertStringContainsString('charged back to the start', $verdict->text);
    }

    /**
     * The button beside the sentence must read the same date the sentence does.
     * A control saying 2027-03-15 under a sentence saying Mar 15, 2027 makes the
     * reader stop and check whether they are the same day.
     */
    public function test_the_date_label_matches_the_sentence(): void
    {
        $verdict = SavingsVersusDebt::forDebts(collect([
            $this->debt([
                'balance' => 4000, 'apr_pct' => 26,
                'promo_apr_pct' => 0, 'promo_ends_on' => '2027-03-15',
            ]),
        ]), $this->today);

        $this->assertSame('Mar 15, 2027', $verdict->promoEndsOnLabel());
        $this->assertStringContainsString($verdict->promoEndsOnLabel(), $verdict->text);
    }

    public function test_an_adverse_verdict_has_no_date_label(): void
    {
        $verdict = SavingsVersusDebt::forDebts(
            collect([$this->debt(['balance' => 10000, 'apr_pct' => 22])]),
            $this->today,
        );

        $this->assertNull($verdict->promoEndsOnLabel());
    }

    /**
     * The third outcome is an absence. A cheap fixed-rate loan is neither losing
     * the reader money nor giving them a date to beat, so there is nothing to
     * put on screen — a neutral verdict would be a paragraph saying "carry on".
     */
    public function test_a_cheap_fixed_rate_with_no_promo_says_nothing(): void
    {
        $this->assertNull(SavingsVersusDebt::forDebts(
            collect([$this->debt(['balance' => 8000, 'apr_pct' => 1.9, 'promo_apr_pct' => null, 'promo_ends_on' => null])]),
            $this->today,
        ));
    }

    /**
     * A promotional debt mixed with a merely-cheap one is not the favorable
     * case: there is a date, but the other balance is not racing it, so the
     * advice would not be true of the selection as a whole.
     */
    public function test_a_promo_mixed_with_a_cheap_fixed_rate_says_nothing(): void
    {
        $this->assertNull(SavingsVersusDebt::forDebts(collect([
            $this->debt([
                'balance' => 1000, 'apr_pct' => 25,
                'promo_apr_pct' => 0, 'promo_ends_on' => '2027-04-01',
            ]),
            $this->debt(['balance' => 8000, 'apr_pct' => 2.5, 'promo_apr_pct' => null, 'promo_ends_on' => null]),
        ]), $this->today));
    }

    /** The cash rate is the boundary, and sitting exactly on it is not adverse. */
    public function test_a_rate_equal_to_the_cash_rate_is_not_adverse(): void
    {
        $verdict = SavingsVersusDebt::forDebts(
            collect([$this->debt(['balance' => 5000, 'apr_pct' => 3.0, 'promo_apr_pct' => null, 'promo_ends_on' => null])]),
            $this->today,
        );

        $this->assertNull($verdict);
    }

    // ---- The rest of the portfolio -----------------------------------------

    /** @return Collection<int, DebtAccount> */
    private function promoCard(bool $deferred = false): Collection
    {
        return collect([$this->debt([
            'name' => 'Promo Card', 'balance' => 4000, 'apr_pct' => 19.99,
            'promo_apr_pct' => 0, 'promo_ends_on' => '2027-03-15',
            'deferred_interest' => $deferred,
        ])]);
    }

    /**
     * A card that would be paid first even with no promotion at all: holding
     * cash for the promo card while it runs is the wrong move.
     */
    public function test_a_costlier_debt_elsewhere_overrules_a_promotion(): void
    {
        $verdict = SavingsVersusDebt::forDebts($this->promoCard(), $this->today, collect([
            $this->debt(['name' => 'Rewards Card', 'balance' => 2500, 'apr_pct' => 27.99]),
        ]));

        $this->assertSame(SavingsVersusDebtVerdict::Adverse, $verdict->verdict);
        $this->assertNull($verdict->promoEndsOn);
        $this->assertStringContainsString('Rewards Card charges 27.99%', $verdict->text);
        $this->assertStringContainsString('Promo Card', $verdict->text);
    }

    public function test_deferred_interest_keeps_the_promotion_favorable(): void
    {
        $verdict = SavingsVersusDebt::forDebts($this->promoCard(deferred: true), $this->today, collect([
            $this->debt(['name' => 'Rewards Card', 'balance' => 2500, 'apr_pct' => 27.99]),
        ]));

        $this->assertSame(SavingsVersusDebtVerdict::Favorable, $verdict->verdict);
    }

    /**
     * Cheaper than the promo card's go-to rate: which to clear first turns on
     * horizon, so the gate offers no opinion and the promotion stands.
     */
    public function test_a_debt_below_the_go_to_rate_does_not_overrule(): void
    {
        $verdict = SavingsVersusDebt::forDebts($this->promoCard(), $this->today, collect([
            $this->debt(['name' => 'Car Loan', 'balance' => 9000, 'apr_pct' => 12]),
        ]));

        $this->assertSame(SavingsVersusDebtVerdict::Favorable, $verdict->verdict);
    }

    public function test_a_cleared_debt_elsewhere_does_not_overrule(): void
    {
        $verdict = SavingsVersusDebt::forDebts($this->promoCard(), $this->today, collect([
            $this->debt(['name' => 'Rewards Card', 'balance' => 0, 'apr_pct' => 27.99]),
        ]));

        $this->assertSame(SavingsVersusDebtVerdict::Favorable, $verdict->verdict);
    }
}
