<?php

namespace Tests\Unit;

use App\Enums\LimitState;
use App\Support\LimitWatch;
use Tests\TestCase;

class LimitWatchTest extends TestCase
{
    public function test_states_step_at_three_quarters_and_nine_tenths(): void
    {
        $at = fn (float $value) => LimitWatch::make('x', $value, 100)->state();

        $this->assertSame(LimitState::Ok, $at(74));
        $this->assertSame(LimitState::Watch, $at(75));
        $this->assertSame(LimitState::Watch, $at(89));
        $this->assertSame(LimitState::Critical, $at(90));
        $this->assertSame(LimitState::Critical, $at(500));
    }

    /**
     * A figure worth reporting without any ceiling to compare against — rows in
     * a table whose growth matters only as a trend. It must read as Ok and draw
     * no bar, not as a division by zero and not as 100% full.
     */
    public function test_a_watch_with_no_ceiling_is_always_ok_and_has_no_bar(): void
    {
        $watch = LimitWatch::make('Sessions', 4_000);

        $this->assertNull($watch->ratio());
        $this->assertSame(LimitState::Ok, $watch->state());
        $this->assertNull($watch->formattedCeiling());
    }

    /**
     * An inverted watch measures headroom, not usage. A 99.4% buffer pool hit
     * rate against a 99% floor is comfortable; reporting the raw ratio would
     * paint every healthy cache red, which is the reading this page most needs
     * to get right.
     */
    public function test_an_inverted_watch_measures_distance_below_the_floor(): void
    {
        $hitRate = fn (float $value) => LimitWatch::make('hit rate', $value, 99, 'percent', inverted: true);

        $this->assertSame(LimitState::Ok, $hitRate(99.4)->state());
        $this->assertSame(LimitState::Ok, $hitRate(99)->state());
        // Well below the floor is the alarming direction.
        $this->assertSame(LimitState::Critical, $hitRate(5)->state());
        $this->assertSame(0.0, $hitRate(99.9)->ratio());
    }

    public function test_it_formats_by_unit(): void
    {
        $this->assertSame('1 KB', LimitWatch::make('x', 1024, null, 'bytes')->formattedValue());
        $this->assertSame('99.5%', LimitWatch::make('x', 99.5, null, 'percent')->formattedValue());
        $this->assertSame('1,234', LimitWatch::make('x', 1234)->formattedValue());
    }
}
