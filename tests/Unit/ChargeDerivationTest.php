<?php

namespace Tests\Unit;

use App\Enums\ChargeStat;
use App\Support\ChargeDerivation;
use Illuminate\Support\Carbon;
use Tests\TestCase;

class ChargeDerivationTest extends TestCase
{
    public function test_the_figure_is_the_basis_times_the_percentage(): void
    {
        $derivation = ChargeDerivation::make(342.00, 40, ChargeStat::Median);

        $this->assertSame(136.80, $derivation->figure());
        $this->assertTrue($derivation->isReduced());
        $this->assertFalse($derivation->isFrozen());
    }

    /**
     * The charge-basis rule, stated as arithmetic: re-deriving from the stored
     * basis is idempotent, where re-deriving from the *result* would compound.
     * This is the defect the whole basis/percentage split exists to prevent —
     * a user who sets 40% and then really does cut their spending must not
     * watch the app trim another 40% off the reduced figure.
     */
    public function test_re_deriving_from_a_stored_basis_does_not_compound(): void
    {
        $first = ChargeDerivation::make(342.00, 40, ChargeStat::Median);

        // Saving again with nothing touched reads the stored basis, not the
        // figure it produced.
        $second = ChargeDerivation::fromArray($first->toArray());

        $this->assertSame($first->figure(), $second->figure());
        $this->assertSame(342.00, $second->basis);
        $this->assertSame(40, $second->pct);

        // What compounding would have looked like, for contrast.
        $this->assertNotSame(
            ChargeDerivation::make($first->figure(), 40, ChargeStat::Median)->figure(),
            $second->figure(),
        );
    }

    public function test_frozen_is_a_real_answer_rather_than_an_absent_one(): void
    {
        $derivation = ChargeDerivation::make(342.00, 0, ChargeStat::Mean);

        $this->assertSame(0.0, $derivation->figure());
        $this->assertTrue($derivation->isFrozen());
        // The basis survives, so re-opening still shows what the card has been
        // seeing beside the user's decision to stop.
        $this->assertFalse($derivation->isEmpty());
    }

    public function test_a_malformed_blob_reads_as_empty(): void
    {
        foreach ([null, [], ['rubbish' => true], ['months' => 'not an array']] as $blob) {
            $derivation = ChargeDerivation::fromArray($blob);

            $this->assertTrue($derivation->isEmpty());
            $this->assertSame(0.0, $derivation->figure());
            $this->assertSame(ChargeStat::Median, $derivation->stat);
        }
    }

    public function test_unknown_keys_are_dropped_and_bad_months_skipped(): void
    {
        $derivation = ChargeDerivation::fromArray([
            'basis' => 200,
            'pct' => 50,
            'stat' => 'mean',
            'invented_by_a_later_release' => ['deeply', 'nested'],
            'months' => [
                ['month' => '2026-01', 'charged' => 180],
                ['charged' => 999],          // no month key
                'not even an array',
                ['month' => '2026-02'],      // no charged key reads as zero
            ],
        ]);

        $this->assertSame(100.0, $derivation->figure());
        $this->assertSame(ChargeStat::Mean, $derivation->stat);
        $this->assertCount(2, $derivation->months);
        $this->assertSame(0.0, $derivation->months[1]['charged']);
        $this->assertArrayNotHasKey('invented_by_a_later_release', $derivation->toArray());
    }

    public function test_an_unrecognised_stat_reads_as_the_default(): void
    {
        $this->assertSame(
            ChargeStat::Median,
            ChargeDerivation::fromArray(['basis' => 10, 'stat' => 'geometric-mean'])->stat,
        );
    }

    public function test_a_percentage_outside_the_dial_is_clamped(): void
    {
        // The figure is basis × pct, so an untrusted blob claiming 4,000% would
        // put a number on screen no control in the app could have produced.
        $this->assertSame(200, ChargeDerivation::fromArray(['basis' => 100, 'pct' => 4000])->pct);
        $this->assertSame(0, ChargeDerivation::fromArray(['basis' => 100, 'pct' => -50])->pct);
    }

    public function test_age_is_measured_from_the_observation_not_the_save(): void
    {
        $derivation = ChargeDerivation::make(
            200, 100, ChargeStat::Median, [], '2026-02-28',
        );

        $this->assertSame(4, $derivation->ageInMonths(Carbon::create(2026, 7, 1)));
        // A hand-typed figure has no observation behind it, so it is not stale
        // — it is just a figure, the same distinction retirement spend makes.
        $this->assertNull(ChargeDerivation::make(200, 100, ChargeStat::Median)->ageInMonths());
    }
}
