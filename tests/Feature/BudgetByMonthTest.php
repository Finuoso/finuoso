<?php

namespace Tests\Feature;

use App\Enums\BillFrequency;
use App\Enums\CashFlow;
use App\Models\Bill;
use App\Models\Budget;
use App\Models\Category;
use App\Models\TrackingEntry;
use App\Models\User;
use App\Services\BudgetAccuracyService;
use App\Services\BudgetByMonth;
use App\Services\BudgetCategoryReportService;
use App\Services\BudgetFocusService;
use App\Services\BudgetMonthReviewService;
use App\Services\BudgetProjectionService;
use App\Services\BudgetReportService;
use App\Services\BudgetSeasonalityService;
use App\Services\GuidanceEvaluator;
use App\Support\GlanceSnapshot;
use App\Support\WorksheetFill;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * The budget-by-month rule: one $3,000 premium due each March on a $3,600 line,
 * read by every page that judges a month.
 */
class BudgetByMonthTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    private Category $line;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2026-08-20 12:00:00');
        $this->user = $this->signIn();
        $this->line = Category::factory()->for($this->user)->create(['name' => 'Insurance', 'cash_flow' => CashFlow::Expense]);
        Budget::factory()->for($this->user)->create(['category_id' => $this->line->id, 'year' => 2026, 'amount' => 3600]);
    }

    private function bill(array $overrides = []): Bill
    {
        return Bill::factory()->for($this->user)->create($overrides + [
            'name' => 'Premium', 'amount' => 3000, 'amount_varies' => false, 'frequency' => BillFrequency::Annual,
            // The date the reader gave is next year's; this March's was before it.
            'anchor_on' => '2027-03-15', 'category_id' => $this->line->id,
        ]);
    }

    /** @param  array<int, float>  $amounts  month => amount */
    private function track(array $amounts, int $year = 2026, ?Category $line = null): void
    {
        foreach ($amounts as $month => $amount) {
            TrackingEntry::factory()->for($this->user)->create([
                'category_id' => ($line ?? $this->line)->id, 'year' => $year, 'month' => $month, 'amount' => $amount,
            ]);
        }
    }

    /** @return array<int, float> */
    private function months(int $year = 2026): array
    {
        return array_map(fn (float $amount) => round($amount, 2), app(BudgetByMonth::class)->forYear($year)->total([$this->line->id]));
    }

    private function expected(): object
    {
        return app(BudgetProjectionService::class)->yearEnd(2026)['categories'][$this->line->id];
    }

    public function test_a_bill_puts_its_amount_in_the_months_it_falls_due(): void
    {
        $this->assertSame(array_fill(1, 12, 300.0), $this->months());

        $this->bill();
        $this->assertSame([3 => 3050.0] + array_fill(1, 12, 50.0), array_replace([3 => 0.0], $this->months()));

        // Every quarter from a date late in the year, read back to its start.
        Bill::query()->delete();
        $this->bill(['amount' => 300, 'frequency' => BillFrequency::Quarterly, 'anchor_on' => '2026-11-30']);
        $this->assertSame([2, 5, 8, 11], array_keys(array_filter($this->months(), fn (float $amount) => $amount > 300)));
    }

    public function test_what_a_bill_says_nothing_about_stays_even(): void
    {
        $even = array_fill(1, 12, 300.0);
        Budget::factory()->for($this->user)->create(['category_id' => $this->line->id, 'year' => 2025, 'amount' => 3600]);

        // Every month alike, however the day falls or a payment lands early.
        $monthly = $this->bill(['amount' => 100, 'frequency' => BillFrequency::Monthly, 'anchor_on' => '2026-09-01']);
        $monthly->dates()->forceCreate(['user_id' => $this->user->id, 'due_on' => '2026-08-01', 'status' => 'paid', 'paid_on' => '2026-07-31']);
        $this->assertSame($even, $this->months());
        Bill::query()->delete();

        // A year that was over before the bill was saved.
        $bill = $this->bill();
        $this->assertSame($even, $this->months(2025));

        $bill->pause();
        $this->travelTo('2026-02-01');
        $bill->forceFill(['paused_at' => now()])->save();
        $this->assertSame($even, $this->months());
        Bill::query()->delete();

        $this->bill(['category_id' => null]);
        Bill::factory()->for(User::factory()->create())->create(['frequency' => BillFrequency::Annual, 'anchor_on' => '2026-03-01', 'category_id' => $this->line->id]);
        $this->assertSame($even, $this->months());
    }

    public function test_a_premium_paid_or_moved_to_another_month_counts_there(): void
    {
        $bill = $this->bill(['anchor_on' => '2026-03-28']);
        $row = $bill->dates()->forceCreate(['user_id' => $this->user->id, 'due_on' => '2026-03-28', 'status' => 'paid', 'paid_on' => '2026-04-02']);
        $this->assertSame([50.0, 3050.0], [$this->months()[3], $this->months()[4]]);

        $row->forceFill(['status' => 'changed', 'paid_on' => null, 'moved_to' => '2026-05-01'])->save();
        $this->assertSame([50.0, 3050.0], [$this->months()[3], $this->months()[5]]);
    }

    public function test_every_report_judges_the_month_by_the_same_budget(): void
    {
        $other = Category::factory()->for($this->user)->create(['cash_flow' => CashFlow::Expense, 'name' => 'Food']);
        $this->track(array_fill(1, 8, 100.0), line: $other);
        $this->track([3 => 3000.0]);

        // Unsaved, the premium's month is ten times its share.
        $this->assertContains('over-budget', $this->nudges());
        $this->assertSame(600.0, app(BudgetFocusService::class)->report(2026)['over']->first()->over);

        $this->bill();
        $this->assertNotContains('over-budget', $this->nudges());
        $this->assertTrue(app(BudgetFocusService::class)->report(2026)['over']->isEmpty());

        $march = app(BudgetMonthReviewService::class)->report(2026, 3);
        $row = $march['sections'][CashFlow::Expense->value]->firstWhere('name', 'Insurance');
        $this->assertSame([3050.0, -50.0], [$row->budget, $row->vs_budget]);

        $detail = app(BudgetCategoryReportService::class)->report(2026, $this->line);
        $this->assertSame([3400.0, -400.0, 0, null], [$detail['expected'], $detail['difference'], $detail['monthsOff'], $detail['share']]);
        $this->assertSame([50.0, 3050.0, 3150.0], [$detail['months'][1]->budget, $detail['months'][2]->budget, $detail['months'][2]->cum_budget]);

        $accuracy = app(BudgetAccuracyService::class)->report(2026);
        $this->assertSame(3400.0, $accuracy['sections'][CashFlow::Expense->value]->flatMap(fn (array $group) => $group['rows'])->firstWhere('name', 'Insurance')->cells[2026]->budget);

        $season = app(BudgetSeasonalityService::class)->report(2026)['sections'][CashFlow::Expense->value]->firstWhere('name', 'Insurance');
        $this->assertSame([300.0, 0], [$season->monthly_budget, $season->months_over_budget]);

        $summary = app(BudgetReportService::class)->summary(2026);
        $this->assertSame([50.0, 3050.0], [$summary['monthly']['budgets'][2], $summary['monthly']['budgets'][3]]);

        $this->get('/reports/budget/2026/category/'.$this->line->id)->assertOk()->assertSee('its bills count in the months they are due');
        $this->get('/reports/budget/2026/focus')->assertOk();
        $this->get('/reports/budget/2026/month?month=3')->assertOk()->assertSee("Against the month's budget", false);
        $this->get('/reports/budget/2026/seasonality')->assertOk();
    }

    /** @return list<string> */
    private function nudges(): array
    {
        return app(GuidanceEvaluator::class)->refresh($this->user)->showing()->pluck('key')->all();
    }

    public function test_a_quiet_month_for_a_bill_is_not_called_missing(): void
    {
        $other = Category::factory()->for($this->user)->create(['cash_flow' => CashFlow::Expense]);
        $this->track([3 => 10.0, 4 => 10.0], line: $other);
        Budget::query()->update(['amount' => 3000]);
        $this->bill();

        $service = app(BudgetMonthReviewService::class);
        $this->assertSame([], $service->report(2026, 4)['missing']);
        $this->assertSame(['Insurance'], $service->report(2026, 3)['missing']);
    }

    public function test_the_projection_adds_the_dates_still_to_come(): void
    {
        $other = Category::factory()->for($this->user)->create(['cash_flow' => CashFlow::Expense]);
        $this->track(array_fill(1, 7, 10.0), line: $other);
        $this->track(array_fill(1, 12, 10.0), 2025, $other);
        // Paid last October, and this March since the renewal moved.
        $this->track([10 => 2900.0], 2025);
        $this->track([3 => 3100.0]);
        $this->assertSame(6000.0, $this->expected()->expected, 'counted twice');

        $bill = $this->bill();
        $this->assertSame([3100.0, 'bills', null, null], [$this->expected()->expected, $this->expected()->basis, $this->expected()->pace, $this->expected()->seasonal]);

        // One still to come, unless it is skipped.
        $bill->startFrom(now()->setDate(2026, 10, 15)->startOfDay())->save();
        TrackingEntry::query()->where(['category_id' => $this->line->id, 'year' => 2026])->delete();
        $this->track([2 => 70.0]);
        // $70 over seven clear months is $10 a month beside the bill.
        $this->assertSame(3120.0, $this->expected()->expected);
        $bill->dates()->forceCreate(['user_id' => $this->user->id, 'due_on' => '2026-10-15', 'status' => 'skipped']);
        $this->assertSame(120.0, $this->expected()->expected);
    }

    public function test_the_worksheet_judges_and_fills_each_month_on_its_own(): void
    {
        $this->track([3 => 3000.0, 4 => 60.0]);
        $this->bill();

        $html = $this->get('/tracking/2026')->assertOk()->getContent();
        $this->assertStringContainsString('data-budget-months="{&quot;1&quot;:50,', $html);
        $this->assertSame(1, substr_count($html, 'currency-input budget-warn'), 'April, $10 past its $50');
        $this->assertSame(0, substr_count($html, 'currency-input budget-alert'));

        $cells = WorksheetFill::budgetCells(2026);
        $this->assertSame(['3050.00', '50.00'], [$cells[$this->line->id.'_3'], $cells[$this->line->id.'_12']]);

        $this->putJson("/tracking/2026/{$this->line->id}/3", ['amount' => '3100'])->assertOk()->assertJsonPath('variance.3', null);
    }

    public function test_a_month_with_no_budget_in_it_is_over_by_all_of_it(): void
    {
        Budget::query()->update(['amount' => 3000]);
        $this->track([4 => 40.0]);
        $this->bill();

        $this->get('/tracking/2026')->assertOk()->assertSee('currency-input budget-alert', false)->assertSee('Budget/mo: 0.00 · +40.00');
    }

    public function test_the_api_keeps_what_its_old_figures_mean(): void
    {
        $this->track([3 => 3000.0]);
        $before = app(GlanceSnapshot::class)->data()['budget'];
        $this->bill();
        $after = app(GlanceSnapshot::class)->data()['budget'];

        foreach (['expense_expected', 'expense_expected_tracked', 'top_over_budget_tracked', 'expense_percent_tracked'] as $field) {
            $this->assertSame($before[$field], $after[$field], $field);
        }
        $this->assertSame(['300.00', '3050.00', 98], [$after['expense_expected_tracked'], $after['expense_expected_by_month'], $after['expense_percent_by_month']]);
        $this->assertSame($before['expense_expected_tracked'], $before['expense_expected_by_month']);
    }
}
