<?php

namespace Tests\Unit;

use App\Enums\GoalTargetSource;
use App\Support\GoalTargetDerivation;
use Illuminate\Support\Carbon;
use Tests\TestCase;

class GoalTargetDerivationTest extends TestCase
{
    public function test_an_absent_blob_reads_as_no_derivation(): void
    {
        $derivation = GoalTargetDerivation::fromArray(null);

        $this->assertTrue($derivation->isEmpty());
        $this->assertFalse($derivation->isDerived());
        $this->assertNull($derivation->source);
        $this->assertSame(0.0, $derivation->amount());
    }

    public function test_an_unrecognised_source_reads_as_no_derivation(): void
    {
        // Deliberately not a fallback to some default source: that would put a
        // recipe on screen the user never chose, and would let a drift nudge
        // fire about arithmetic nobody asked for.
        $derivation = GoalTargetDerivation::fromArray([
            'source' => 'months_of_moonbeams',
            'params' => ['months' => 6],
            'basis' => 3000.0,
        ]);

        $this->assertTrue($derivation->isEmpty());
        $this->assertSame(0.0, $derivation->amount());
    }

    public function test_a_malformed_blob_does_not_throw(): void
    {
        $derivation = GoalTargetDerivation::fromArray([
            'source' => GoalTargetSource::MonthsOfExpenses->value,
            'params' => 'not an array',
            'basis' => 'not a number',
            'unknown_key' => ['nested' => true],
        ]);

        $this->assertTrue($derivation->isDerived());
        $this->assertSame(0.0, $derivation->basis);
        $this->assertSame(1, $derivation->months());
    }

    public function test_the_target_is_recomputed_from_the_basis_and_the_months(): void
    {
        $derivation = GoalTargetDerivation::make(
            GoalTargetSource::MonthsOfExpenses,
            ['months' => 6],
            3067.42,
        );

        $this->assertSame(18404.52, $derivation->amount());
    }

    public function test_a_sinking_fund_target_is_the_basis_itself(): void
    {
        $derivation = GoalTargetDerivation::make(
            GoalTargetSource::AnnualBudget,
            ['category_id' => 12],
            1440.0,
        );

        $this->assertFalse(GoalTargetSource::AnnualBudget->multiplied());
        $this->assertSame(1440.0, $derivation->amount());
    }

    public function test_the_month_count_is_clamped_rather_than_trusted(): void
    {
        // The target is the basis times this, so a blob claiming 900 months
        // would put a number on screen no control in the app could produce.
        $this->assertSame(36, GoalTargetDerivation::fromArray([
            'source' => GoalTargetSource::MonthsOfExpenses->value,
            'params' => ['months' => 900],
            'basis' => 100.0,
        ])->months());

        $this->assertSame(1, GoalTargetDerivation::fromArray([
            'source' => GoalTargetSource::MonthsOfExpenses->value,
            'params' => ['months' => -4],
            'basis' => 100.0,
        ])->months());
    }

    public function test_parameters_from_another_source_are_dropped(): void
    {
        $derivation = GoalTargetDerivation::make(
            GoalTargetSource::AnnualBudget,
            ['category_id' => 7, 'months' => 6, 'groups' => ['Housing']],
            1200.0,
        );

        $this->assertSame(['category_id' => 7], $derivation->params);
        $this->assertSame(0, $derivation->months());
        $this->assertSame([], $derivation->groups());
    }

    public function test_it_round_trips_through_storage(): void
    {
        $original = GoalTargetDerivation::make(
            GoalTargetSource::MonthsOfExpenses,
            ['months' => 3, 'groups' => ['Housing', 'Food']],
            2500.0,
            '2026-09-06',
        );

        $restored = GoalTargetDerivation::fromArray($original->toArray());

        $this->assertSame($original->source, $restored->source);
        $this->assertSame($original->basis, $restored->basis);
        $this->assertSame($original->months(), $restored->months());
        $this->assertSame($original->groups(), $restored->groups());
        $this->assertSame($original->computedAt, $restored->computedAt);
        $this->assertSame($original->amount(), $restored->amount());
    }

    public function test_reopening_and_resaving_writes_the_same_number(): void
    {
        // The charge-basis rule, one level up: the basis is stored with the
        // figure it was taken of, so a save that changes no input cannot move
        // the target. Without it, "6 months of expenses" would be re-evaluated
        // against a fresh reading on every save and the goal would chase itself.
        $committed = GoalTargetDerivation::make(
            GoalTargetSource::MonthsOfExpenses,
            ['months' => 6],
            3067.42,
        );

        $reopened = GoalTargetDerivation::fromArray($committed->toArray());
        $resaved = GoalTargetDerivation::make(
            $reopened->source,
            $reopened->params,
            $reopened->basis,
        );

        $this->assertSame($committed->amount(), $resaved->amount());
        $this->assertSame($committed->toArray()['basis'], $resaved->toArray()['basis']);
    }

    public function test_a_typed_target_has_no_age(): void
    {
        $this->assertNull(GoalTargetDerivation::empty()->ageInDays());
    }

    public function test_a_derived_target_ages_from_the_day_it_was_computed(): void
    {
        $derivation = GoalTargetDerivation::make(
            GoalTargetSource::AnnualBudget,
            ['group_name' => 'Insurance'],
            1440.0,
            '2026-06-06',
        );

        $this->assertSame(92, $derivation->ageInDays(Carbon::parse('2026-09-06')));
    }

    public function test_every_source_declares_its_own_copy(): void
    {
        foreach (GoalTargetSource::cases() as $source) {
            $this->assertNotSame('', trim($source->label()));
            $this->assertNotSame('', trim($source->description()));
        }
    }

    /**
     * The goal card prints "$X <suffix> when you set it" for every unmultiplied
     * source. It used to print the literal "a year", which is the sinking fund's
     * phrase and reads as nonsense against a card balance, so each source names
     * its own — and the multiplied one declares null because the card spells its
     * working out in full instead.
     */
    public function test_every_unmultiplied_source_names_what_its_basis_is(): void
    {
        foreach (GoalTargetSource::cases() as $source) {
            if ($source->multiplied()) {
                $this->assertNull($source->basisSuffix(), $source->value.' should not need a suffix');

                continue;
            }

            $this->assertNotNull($source->basisSuffix(), $source->value.' must say what its basis is');
            $this->assertNotSame('', trim((string) $source->basisSuffix()));
        }
    }

    public function test_only_the_emergency_fund_multiplies_its_basis(): void
    {
        // Every other source's target *is* its basis, which is what amount()'s
        // default arm rests on. A source added later inherits that reading, so
        // this is the test that has to fail if one should not.
        foreach (GoalTargetSource::cases() as $source) {
            $this->assertSame(
                $source === GoalTargetSource::MonthsOfExpenses,
                $source->multiplied(),
                $source->value,
            );
        }
    }

    public function test_a_whole_figure_source_ignores_a_stray_month_count(): void
    {
        $derivation = GoalTargetDerivation::fromArray([
            'source' => GoalTargetSource::DebtBalances->value,
            'params' => ['months' => 6],
            'basis' => 4200.0,
        ]);

        $this->assertSame(4200.0, $derivation->amount());
    }
}
