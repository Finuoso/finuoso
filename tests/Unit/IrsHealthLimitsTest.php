<?php

namespace Tests\Unit;

use App\Support\Data\IrsHealthLimits;
use PHPUnit\Framework\TestCase;

class IrsHealthLimitsTest extends TestCase
{
    public function test_every_year_is_whole_cited_and_ordered_self_below_family(): void
    {
        foreach (IrsHealthLimits::years() as $year) {
            $limits = IrsHealthLimits::forYear($year);

            $this->assertNotNull($limits);
            $this->assertStringContainsString('Rev. Proc.', IrsHealthLimits::source($year));
            $this->assertLessThan($limits->hsaFamily, $limits->hsaSelf);
            $this->assertLessThan($limits->hdhpMinDeductibleFamily, $limits->hdhpMinDeductibleSelf);
            $this->assertLessThan($limits->hdhpMaxOopFamily, $limits->hdhpMaxOopSelf);
            $this->assertSame($limits->fsaMax === null, $limits->fsaCarryover === null);
        }
    }

    public function test_the_years_run_without_gaps_and_only_rise(): void
    {
        $years = IrsHealthLimits::years();
        $this->assertSame(range(min($years), max($years)), $years);

        foreach (array_slice($years, 1) as $year) {
            $this->assertGreaterThanOrEqual(IrsHealthLimits::forYear($year - 1)->hsaFamily, IrsHealthLimits::forYear($year)->hsaFamily);
        }
    }

    public function test_a_year_that_is_not_bundled_is_not_guessed_at(): void
    {
        $this->assertNull(IrsHealthLimits::forYear(1999));
        $this->assertNull(IrsHealthLimits::source(1999));
    }

    public function test_the_catch_up_is_added_on_top_of_either_limit(): void
    {
        $limits = IrsHealthLimits::forYear(2026);

        $this->assertSame(4400.0, $limits->hsaLimit(false, false));
        $this->assertSame(9750.0, $limits->hsaLimit(true, true));
    }
}
