<?php

namespace Tests\Unit;

use App\Bills\BillSchedule;
use App\Enums\BillFrequency;
use Illuminate\Support\Carbon;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** The due dates of a bill, worked out from one of them (docs/bills-rules.md). */
class BillScheduleTest extends TestCase
{
    private function schedule(string $anchor, BillFrequency $frequency, ?string $ends = null): BillSchedule
    {
        return new BillSchedule(Carbon::parse($anchor), $frequency, $ends ? Carbon::parse($ends) : null);
    }

    /** @return list<array{BillFrequency, string}> */
    public static function secondDates(): array
    {
        return [
            [BillFrequency::Weekly, '2026-01-22'],
            [BillFrequency::Biweekly, '2026-01-29'],
            [BillFrequency::Monthly, '2026-02-15'],
            [BillFrequency::Bimonthly, '2026-03-15'],
            [BillFrequency::Quarterly, '2026-04-15'],
            [BillFrequency::Semiannual, '2026-07-15'],
            [BillFrequency::Annual, '2027-01-15'],
        ];
    }

    #[DataProvider('secondDates')]
    public function test_each_frequency_finds_the_date_after_the_first(BillFrequency $frequency, string $second): void
    {
        $schedule = $this->schedule('2026-01-15', $frequency);

        $this->assertSame('2026-01-15', $schedule->onOrAfter(Carbon::parse('2026-01-15'))->toDateString());
        $this->assertSame($second, $schedule->onOrAfter(Carbon::parse('2026-01-16'))->toDateString());
        $this->assertSame($second, $schedule->onOrAfter(Carbon::parse($second))->toDateString());
        $this->assertSame('2026-01-15', $schedule->before(Carbon::parse($second))->toDateString());
    }

    #[DataProvider('secondDates')]
    public function test_every_date_agrees_with_counting_from_the_anchor(BillFrequency $frequency, string $second): void
    {
        // The 31st, so the months that lack one are in play.
        $anchor = Carbon::parse('2023-08-31');
        $schedule = new BillSchedule($anchor, $frequency);
        $dates = array_map(fn (int $n) => $frequency->after($anchor, $n)->toDateString(), range(0, 260));

        for ($day = $anchor->copy()->subDays(3); $day->year < 2028; $day->addDay()) {
            $key = $day->toDateString();
            $onOrAfter = current(array_filter($dates, fn (string $date) => $date >= $key));
            $before = array_filter($dates, fn (string $date) => $date < $key);

            $this->assertSame($onOrAfter, $schedule->onOrAfter($day)->toDateString(), "on or after {$key}");
            $this->assertSame(end($before) ?: null, $schedule->before($day)?->toDateString(), "before {$key}");
            $this->assertSame(in_array($key, $dates, true), $schedule->includes($day), "includes {$key}");
        }
    }

    public function test_a_bill_due_on_the_31st_goes_back_to_the_31st(): void
    {
        $schedule = $this->schedule('2026-01-31', BillFrequency::Monthly);

        $this->assertSame('2026-02-28', $schedule->onOrAfter(Carbon::parse('2026-02-01'))->toDateString());
        $this->assertSame('2026-03-31', $schedule->onOrAfter(Carbon::parse('2026-03-01'))->toDateString());
    }

    public function test_nothing_falls_due_before_the_first_date_or_after_the_end(): void
    {
        $schedule = $this->schedule('2026-01-15', BillFrequency::Monthly, '2026-03-20');

        $this->assertNull($schedule->before(Carbon::parse('2026-01-15')));
        $this->assertNull($schedule->onOrAfter(Carbon::parse('2026-03-16')));
        $this->assertSame('2026-03-15', $schedule->before(Carbon::parse('2027-01-01'))->toDateString());
        $this->assertFalse($schedule->includes(Carbon::parse('2026-04-15')));
        $this->assertSame('2026-04-15', $schedule->withoutEnd()->onOrAfter(Carbon::parse('2026-03-16'))->toDateString());
    }

    /** @return list<array{string, int, list<string>}> */
    public static function twiceAMonth(): array
    {
        return [
            'the 1st and 15th' => ['2027-01-01', 15, ['2027-01-01', '2027-01-15', '2027-02-01', '2027-02-15', '2027-03-01']],
            'from the later of the two' => ['2027-01-15', 1, ['2027-01-15', '2027-02-01', '2027-02-15', '2027-03-01', '2027-03-15']],
            'the 15th and the last day' => ['2027-01-15', 31, ['2027-01-15', '2027-01-31', '2027-02-15', '2027-02-28', '2027-03-15', '2027-03-31']],
            'starting on a short last day' => ['2027-02-28', 15, ['2027-02-28', '2027-03-15', '2027-03-31', '2027-04-15', '2027-04-30']],
        ];
    }

    /** @param  list<string>  $dates */
    #[DataProvider('twiceAMonth')]
    public function test_twice_a_month_alternates_between_its_two_days(string $anchor, int $secondDay, array $dates): void
    {
        $schedule = new BillSchedule(Carbon::parse($anchor), BillFrequency::Semimonthly, null, $secondDay);
        $previous = null;

        for ($day = Carbon::parse($dates[0]); $day->toDateString() <= end($dates); $day->addDay()) {
            $key = $day->toDateString();
            $this->assertSame(current(array_filter($dates, fn ($date) => $date >= $key)), $schedule->onOrAfter($day)->toDateString(), "on or after {$key}");
            $this->assertSame($previous, $schedule->before($day)?->toDateString(), "before {$key}");
            $this->assertSame(in_array($key, $dates, true), $schedule->includes($day), "includes {$key}");
            $previous = in_array($key, $dates, true) ? $key : $previous;
        }
    }

    public function test_two_days_a_short_month_would_join_are_known(): void
    {
        $this->assertTrue(BillFrequency::daysCollide(Carbon::parse('2027-01-15'), 15));
        $this->assertTrue(BillFrequency::daysCollide(Carbon::parse('2027-01-30'), 31));
        $this->assertTrue(BillFrequency::daysCollide(Carbon::parse('2027-02-28'), 29));
        $this->assertFalse(BillFrequency::daysCollide(Carbon::parse('2027-01-31'), 1));
        $this->assertFalse(BillFrequency::daysCollide(Carbon::parse('2027-01-15'), 31));
    }
}
