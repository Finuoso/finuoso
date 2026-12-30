<?php

namespace Tests\Feature;

use App\Enums\CashFlow;
use App\Models\Category;
use App\Models\HealthComparison;
use App\Models\TrackingEntry;
use App\Models\User;
use App\Services\HealthTrackedSpendReader;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

class HealthTrackedSpendTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    public function test_mixed_insurance_is_visible_but_excluded_from_both_totals(): void
    {
        $this->track($this->category('Insurance and Property Tax', 'Health'), 2026, 1, 11457.36);
        $this->track($this->category('Health Insurance', 'Health'), 2026, 1, 800);
        $this->track($this->category('Medical', 'Health'), 2026, 1, 90);

        [$year] = $this->read(2027);
        $this->assertSame(800.0, $year['premiums']);
        $this->assertSame(90.0, $year['care']);
        $this->assertCount(3, $year['rows']);
        $comparison = HealthComparison::where('user_id', $this->user->id)->firstOrFail();
        $this->get("/health-insurance/{$comparison->id}/care")->assertOk()
            ->assertSee('Insurance and Property Tax')->assertSee('excluded from totals');
    }

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-10-10');
        $this->user = $this->signIn();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function category(string $name, string $group, CashFlow $flow = CashFlow::Expense): Category
    {
        return Category::factory()->for($this->user)->create(['name' => $name, 'group_name' => $group, 'cash_flow' => $flow]);
    }

    private function track(Category $category, int $year, int $month, float $amount): void
    {
        TrackingEntry::factory()->for($this->user)->create([
            'category_id' => $category->id, 'year' => $year, 'month' => $month, 'amount' => $amount,
        ]);
    }

    private function read(int $planYear): array
    {
        return app(HealthTrackedSpendReader::class)->for(
            HealthComparison::factory()->for($this->user)->create(['plan_year' => $planYear])
        );
    }

    public function test_health_categories_are_found_by_meaning_and_premiums_are_kept_apart(): void
    {
        $medical = $this->category('Medical & Dental', 'Health');
        $pharmacy = $this->category('Prescriptions', 'Everyday');
        $premiums = $this->category('Health Insurance', 'Health');
        $groceries = $this->category('Groceries', 'Food');

        $this->track($medical, 2026, 1, 300);
        $this->track($medical, 2026, 2, 200);
        $this->track($pharmacy, 2026, 2, 45);
        $this->track($premiums, 2026, 1, 800);
        $this->track($groceries, 2026, 1, 999);

        [$year] = $this->read(2027);

        $this->assertSame(2026, $year['year']);
        $this->assertSame(2, $year['months']);
        $this->assertSame(545.0, $year['care']);
        $this->assertSame(800.0, $year['premiums']);
        $this->assertSame(['Health Insurance', 'Medical & Dental', 'Prescriptions'], array_column($year['rows'], 'name'));
    }

    public function test_insurance_that_names_nothing_but_health_counts_as_premiums(): void
    {
        $this->track($this->category('Insurance', 'Health'), 2026, 1, 500);
        $this->track($this->category('Dental & Vision Insurance', 'Health'), 2026, 1, 60);
        // "Care" contains "car", which must not read as car insurance.
        $this->track($this->category('Health Care Insurance', 'Health'), 2026, 1, 800);

        [$year] = $this->read(2027);

        $this->assertSame(1360.0, $year['premiums']);
        $this->assertSame(0.0, $year['care']);
        $this->assertSame([true, true, true], array_column($year['rows'], 'premiums'));
    }

    public function test_an_apostrophe_does_not_make_home_cover_a_health_premium(): void
    {
        foreach (["Homeowner's Insurance", 'Homeowner’s Insurance', "Renter's Insurance", 'Renters Insurance'] as $name) {
            $this->track($this->category($name, 'Health'), 2026, 1, 100);
        }

        [$year] = $this->read(2027);

        $this->assertSame(0.0, $year['premiums']);
        $this->assertSame(0.0, $year['care']);
        $this->assertSame([null, null, null, null], array_column($year['rows'], 'premiums'));
    }

    public function test_income_named_like_health_is_not_spending(): void
    {
        $this->track($this->category('Health', 'Health', CashFlow::Income), 2026, 1, 500);

        $this->assertSame([], $this->read(2027));
    }

    public function test_only_the_two_years_before_the_plan_year_and_never_the_future(): void
    {
        $medical = $this->category('Medical', 'Health');
        foreach ([2023, 2024, 2025, 2026] as $year) {
            $this->track($medical, $year, 1, 100);
        }

        $this->assertSame([2026, 2025], array_column($this->read(2027), 'year'));
        $this->assertSame([2025, 2024], array_column($this->read(2026), 'year'));
        $this->assertSame([], $this->read(2029));
    }

    public function test_the_care_tab_shows_it_beside_the_estimate(): void
    {
        $comparison = HealthComparison::factory()->for($this->user)->create(['plan_year' => 2027]);
        $this->track($this->category('Pharmacy', 'Health'), 2026, 3, 123);

        $this->get("/health-insurance/{$comparison->id}/care")
            ->assertOk()
            ->assertSee('What you actually spent before')
            ->assertSee('$123');
    }

    public function test_another_users_tracking_never_appears(): void
    {
        $theirs = Category::factory()->create(['name' => 'Medical', 'group_name' => 'Health', 'cash_flow' => CashFlow::Expense]);
        TrackingEntry::factory()->create(['user_id' => $theirs->user_id, 'category_id' => $theirs->id, 'year' => 2026, 'month' => 1, 'amount' => 500]);

        $this->assertSame([], $this->read(2027));
    }
}
