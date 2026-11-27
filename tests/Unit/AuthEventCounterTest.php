<?php

namespace Tests\Unit;

use App\Enums\AuthEventKind;
use App\Services\AuthEventCounter;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class AuthEventCounterTest extends TestCase
{
    use RefreshDatabase;

    private function counter(): AuthEventCounter
    {
        return app(AuthEventCounter::class);
    }

    /**
     * The whole point of the unique index: two events of one kind on one day
     * are one row with a total of 2, not two rows. If the upsert's conflict
     * target were wrong this would still "pass" a naive count() assertion, so
     * the row count is asserted too.
     */
    public function test_recording_twice_increments_one_row(): void
    {
        $counter = $this->counter();

        $counter->record(AuthEventKind::Login);
        $counter->record(AuthEventKind::Login);
        $counter->record(AuthEventKind::Login);

        $this->assertSame(3, $counter->forDate(AuthEventKind::Login));
        $this->assertSame(1, DB::table('auth_event_counts')->count());
    }

    public function test_kinds_and_dates_stay_separate(): void
    {
        $counter = $this->counter();
        $today = CarbonImmutable::now();

        $counter->record(AuthEventKind::Login, $today);
        $counter->record(AuthEventKind::FailedLogin, $today);
        $counter->record(AuthEventKind::Login, $today->subDays(2));

        $this->assertSame(1, $counter->forDate(AuthEventKind::Login, $today));
        $this->assertSame(1, $counter->forDate(AuthEventKind::FailedLogin, $today));
        $this->assertSame(1, $counter->forDate(AuthEventKind::Login, $today->subDays(2)));
        $this->assertSame(0, $counter->forDate(AuthEventKind::FailedLogin, $today->subDays(2)));
    }

    public function test_since_sums_the_window_and_excludes_older_days(): void
    {
        $counter = $this->counter();
        $now = CarbonImmutable::now();

        $counter->record(AuthEventKind::Login, $now);
        $counter->record(AuthEventKind::Login, $now->subDays(6));
        // One day outside a 7-day window that includes today.
        $counter->record(AuthEventKind::Login, $now->subDays(7));

        $this->assertSame(2, $counter->since(AuthEventKind::Login, 7));
    }

    /**
     * A quiet day writes no row, so the raw query would draw a line straight
     * from one busy day to the next — which reads as "no data" rather than as
     * "no logins", the opposite conclusion. The series has to fill the gaps.
     */
    public function test_series_fills_quiet_days_with_zero(): void
    {
        $counter = $this->counter();
        $now = CarbonImmutable::now();

        $counter->record(AuthEventKind::Login, $now);
        $counter->record(AuthEventKind::Login, $now->subDays(3));

        $series = $counter->series(AuthEventKind::Login, 5);

        $this->assertCount(5, $series);
        $this->assertSame(1, $series[$now->toDateString()]);
        $this->assertSame(1, $series[$now->subDays(3)->toDateString()]);
        $this->assertSame(0, $series[$now->subDays(1)->toDateString()]);
        $this->assertSame(0, $series[$now->subDays(2)->toDateString()]);

        // Oldest first, so a sparkline drawn straight from array_values() runs
        // left to right in time.
        $this->assertSame($now->subDays(4)->toDateString(), array_key_first($series));
        $this->assertSame($now->toDateString(), array_key_last($series));
    }
}
