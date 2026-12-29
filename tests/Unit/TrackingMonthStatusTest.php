<?php

namespace Tests\Unit;

use App\Support\TrackingMonthStatus;
use Illuminate\Support\Carbon;
use PHPUnit\Framework\TestCase;

class TrackingMonthStatusTest extends TestCase
{
    /** @return list<int> */
    private function counted(int $year, array $filled): array
    {
        return array_keys(array_filter(
            TrackingMonthStatus::forYear($year, $filled, Carbon::create(2026, 8, 9)),
            fn (TrackingMonthStatus $status) => $status->counted,
        ));
    }

    public function test_a_gap_and_a_figure_typed_ahead_are_both_left_out(): void
    {
        $this->assertSame([2, 5, 8], $this->counted(2026, [2, 5, 8, 11]));
        $this->assertSame([2, 11], $this->counted(2025, [2, 11]), 'every month of a past year has begun');
        $this->assertSame([], $this->counted(2027, [1]), 'and none of a future one');
    }

    public function test_the_title_says_why_a_month_is_left_out(): void
    {
        $status = TrackingMonthStatus::forYear(2026, [7, 8], Carbon::create(2026, 8, 9));

        $this->assertStringContainsString('Nothing entered for March', $status[3]->title());
        $this->assertStringContainsString('September 2026 has not started', $status[9]->title());
        $this->assertSame('', $status[7]->title(), 'a finished, counted month needs no note');
        $this->assertStringContainsString('August is still in progress', $status[8]->title());
        $this->assertTrue($status[8]->current);

        $empty = TrackingMonthStatus::forYear(2026, [], Carbon::create(2026, 8, 9));
        $this->assertStringContainsString('Nothing entered for August', $empty[8]->title());
    }
}
