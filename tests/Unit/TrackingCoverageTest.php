<?php

namespace Tests\Unit;

use App\Enums\TrackingSource;
use App\Models\Category;
use App\Models\TrackingEntry;
use App\Models\User;
use App\Support\TrackingCoverage;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class TrackingCoverageTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();
        $this->user = $this->signIn();
    }

    public function test_it_counts_categories_and_months_separately(): void
    {
        [$food, $rent] = $this->categories(2);

        // Two categories across three months — four entries, but the figure a
        // reader wants is "2 of N categories", never the entry count, which runs
        // into the hundreds and reads as a bug against a twelve-month year.
        $this->entry($food, 2023, 1);
        $this->entry($food, 2023, 2);
        $this->entry($rent, 2023, 2);
        $this->entry($rent, 2023, 3);

        $coverage = TrackingCoverage::forYear(2023);

        $this->assertSame(2, $coverage['entered']);
        $this->assertSame(2, $coverage['total']);
        $this->assertSame(3, $coverage['months']);
    }

    public function test_an_explicit_zero_counts_as_entered(): void
    {
        // The tracking rule seen from this side: a category deliberately marked
        // as nothing spent is entered; a blank one is not.
        [$food] = $this->categories(1);
        $this->entry($food, 2023, 1, 0);

        $this->assertSame(1, TrackingCoverage::forYear(2023)['entered']);
    }

    public function test_estimated_entries_are_counted(): void
    {
        [$food] = $this->categories(1);
        $this->entry($food, 2023, 1, 100, TrackingSource::Estimate);
        $this->entry($food, 2023, 2, 100, TrackingSource::Manual);

        $this->assertSame(1, TrackingCoverage::forYear(2023)['estimated']);
    }

    public function test_a_year_with_nothing_answers_with_zeroes(): void
    {
        $this->categories(3);

        $coverage = TrackingCoverage::forYear(2019);

        $this->assertSame(0, $coverage['entered']);
        $this->assertSame(0, $coverage['months']);
        // Still reports the denominator: the caller asked about this year by
        // name, and "0 of 3" says more than an absent row.
        $this->assertSame(3, $coverage['total']);
    }

    public function test_by_year_returns_every_tracked_year_newest_first(): void
    {
        [$food] = $this->categories(1);
        $this->entry($food, 2022, 1);
        $this->entry($food, 2024, 1);
        $this->entry($food, 2023, 1);

        $this->assertSame([2024, 2023, 2022], array_keys(TrackingCoverage::byYear()));
    }

    public function test_fully_entered_counts_only_categories_with_all_twelve_months(): void
    {
        [$food, $rent] = $this->categories(2);

        foreach (range(1, 12) as $month) {
            $this->entry($food, 2023, $month);
        }
        $this->entry($rent, 2023, 1);

        $this->assertSame(1, TrackingCoverage::fullyEnteredCounts()[2023]);
    }

    public function test_fully_entered_counts_are_grouped_per_year(): void
    {
        [$food] = $this->categories(1);

        foreach (range(1, 12) as $month) {
            $this->entry($food, 2022, $month);
        }
        $this->entry($food, 2023, 1);

        $counts = TrackingCoverage::fullyEnteredCounts();

        $this->assertSame(1, $counts[2022]);
        $this->assertSame(0, $counts[2023]);
    }

    public function test_another_users_entries_are_not_counted(): void
    {
        $other = User::factory()->create();
        $theirs = Category::factory()->for($other)->create();
        TrackingEntry::factory()->for($other)->for($theirs)->create(['year' => 2023, 'month' => 1]);

        $this->categories(1);

        $this->assertSame(0, TrackingCoverage::forYear(2023)['entered']);
    }

    /** @return list<Category> */
    private function categories(int $count): array
    {
        return Category::factory()->count($count)->for($this->user)->create()->all();
    }

    private function entry(Category $category, int $year, int $month, float $amount = 100, ?TrackingSource $source = null): void
    {
        TrackingEntry::factory()->for($this->user)->for($category)->create([
            'year' => $year,
            'month' => $month,
            'amount' => $amount,
            'source' => $source ?? TrackingSource::Manual,
        ]);
    }
}
