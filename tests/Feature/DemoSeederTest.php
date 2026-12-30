<?php

namespace Tests\Feature;

use App\Models\Bill;
use App\Models\Budget;
use App\Models\Category;
use App\Models\DebtAccount;
use App\Models\HealthComparison;
use App\Models\TrackingEntry;
use App\Models\User;
use App\Services\GuidanceEvaluator;
use Database\Seeders\DemoSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * The demo seeder is manual-QA tooling that nothing else runs, which is how it
 * spent a month stopping halfway (a ledger row naming a category the list had
 * renamed) without anyone noticing. Health insurance is its last step, so a
 * comparison existing is the proof it ran to the end; running it twice pins
 * that a re-seed is safe, which its own docblocks promise.
 */
class DemoSeederTest extends TestCase
{
    use RefreshDatabase;

    /**
     * Faker reseeds PHP's shared generator when a Generator is destroyed. One
     * left in memory by an earlier test, collected partway through the seeding,
     * would undo the demo's fixed seed and change its amounts, so collect them now.
     */
    protected function setUp(): void
    {
        parent::setUp();

        gc_collect_cycles();
    }

    public function test_it_runs_to_the_end_and_can_run_again(): void
    {
        $this->seed(DemoSeeder::class);
        $this->seed(DemoSeeder::class);

        $owner = User::query()->where('email', 'owner@finuoso.local')->sole();

        $this->assertSame(1, HealthComparison::query()->where('user_id', $owner->id)->count());
    }

    public function test_no_demo_bill_is_waiting_for_an_answer(): void
    {
        $this->travelTo(now()->setDate(now()->year, 1, 31));
        $this->seed(DemoSeeder::class);

        $bills = Bill::query()->with('dates')->get();
        $this->assertCount(8, $bills);

        foreach ($bills->reject->isPaused() as $bill) {
            $this->assertNull($bill->agenda()->unanswered, $bill->name);
            $this->assertNotNull($bill->agenda()->next, $bill->name);
        }
    }

    public function test_fixed_lines_hold_steady_and_history_covers_five_years(): void
    {
        $this->seed(DemoSeeder::class);
        $year = now()->year;
        $line = fn (string $name) => Category::query()->where('name', $name)->sole();
        $tracked = fn (string $name, int $y) => TrackingEntry::query()
            ->where('category_id', $line($name)->id)->where('year', $y)->pluck('amount', 'month')
            ->map(fn ($amount) => (float) $amount);

        // A fixed line is one amount all year, not a wobble around one.
        foreach (['Rent/Mortgage', 'Paycheck', 'Transfer to Savings'] as $name) {
            $this->assertCount(12, $tracked($name, $year - 1), $name);
            $this->assertCount(1, $tracked($name, $year - 1)->unique(), $name);
        }

        // The fifth year, and the mortgage lower in it (escrow rises each January).
        $this->assertCount(12, $tracked('Groceries', $year - 4));
        $this->assertLessThan($tracked('Rent/Mortgage', $year)->first(), $tracked('Rent/Mortgage', $year - 4)->first());

        // The car: the old loan, a gap with no payment at all, then the new one.
        $car = collect(range(4, 0))->flatMap(fn (int $back) => $tracked('Car Payment', $year - $back)
            ->mapWithKeys(fn ($amount, $month) => [sprintf('%d-%02d', $year - $back, $month) => $amount]));
        $newCar = now()->startOfMonth()->subMonths(24)->format('Y-m');
        $this->assertSame([289.0, 425.0], $car->unique()->values()->all());
        $this->assertTrue($car->filter(fn ($a, $ym) => $ym >= $newCar)->every(fn ($a) => $a === 425.0));
        $this->assertNull($car->get(now()->startOfMonth()->subMonths(25)->format('Y-m')));

        // This year's budgets are what the debt and retirement demos are built on.
        foreach (['Car Payment' => 5100, 'Credit Card Payments' => 12000, 'To Retirement' => 3600, 'Paycheck' => 76800] as $name => $amount) {
            $this->assertEquals($amount, (float) Budget::query()->where('category_id', $line($name)->id)->where('year', $year)->value('amount'), $name);
        }
    }

    public function test_this_years_planner_and_worksheet_carry_notes(): void
    {
        // January seeds only January as tracked; pin a month that leaves the
        // worksheet's notes something to land on.
        $this->travelTo(now()->setDate(now()->year, 9, 1));
        $this->seed(DemoSeeder::class);
        $year = now()->year;

        $this->assertSame(3, Budget::query()->where('year', $year)->whereNotNull('note')->count());
        $this->assertSame(0, Budget::query()->where('year', '!=', $year)->whereNotNull('note')->count());

        // Utilities in January, Restaurants in May, Fuel in July, plus the
        // medical spike if this year's landed in a tracked month.
        $notes = TrackingEntry::query()->where('year', $year)->whereNotNull('note')->count();
        $this->assertGreaterThanOrEqual(3, $notes);
        $this->assertLessThanOrEqual(4, $notes);
    }

    /**
     * The demo's Suggestions page is a showcase, not a backlog: five at most,
     * whichever month it is built in, and the first one offers its own action.
     */
    #[DataProvider('buildMonths')]
    public function test_the_demo_offers_five_suggestions_at_most_and_leads_with_an_action(int $month): void
    {
        config(['finuoso.demo.snapshot' => true]);
        $this->travelTo(now()->setDate(now()->year, $month, 1)->setTime(6, 0));
        $this->seed(DemoSeeder::class);
        $this->signIn(User::query()->where('email', 'owner@finuoso.local')->sole());

        $showing = app(GuidanceEvaluator::class)->snapshot(auth()->user())->showing();
        $keys = $showing->map(fn ($nudge) => $nudge->key)->values()->all();

        $this->assertLessThanOrEqual(5, count($keys), implode(', ', $keys));
        $this->assertSame('debt-charges-unmodelled', $keys[0]);
        $this->assertNotNull($showing->first()->action);
        foreach (['insurance-coverage-runs-out', 'high-apr-vs-savings', 'retirement-strategy-unapplied'] as $key) {
            $this->assertContains($key, $keys);
        }
    }

    /** @return array<string, array{int}> */
    public static function buildMonths(): array
    {
        return ['January, the thin month' => [1], 'July' => [7], 'December' => [12]];
    }

    /** The card is a debt and an account, and the two must not disagree. */
    public function test_the_visa_owes_the_same_as_a_debt_and_as_a_card(): void
    {
        $this->travelTo(now()->setDate(now()->year, 9, 1));
        $this->seed(DemoSeeder::class);
        $this->seed(DemoSeeder::class);

        $visa = DebtAccount::query()->where('name', 'Visa')->sole();
        $this->assertSame((float) $visa->balance, $visa->account->owedBalance());

        // Six payments, each half of a pair that fills the budget line.
        $this->assertSame(6, $visa->account->transactions()->whereNotNull('transfer_id')->count());
    }

    public function test_it_refuses_to_run_in_production(): void
    {
        // --force, as the demo workflow passes it: without it db:seed's own
        // production prompt declines first and proves nothing about the guard.
        $this->app->detectEnvironment(fn () => 'production');

        try {
            $this->artisan('db:seed', ['--class' => DemoSeeder::class, '--force' => true]);
            $this->fail('DemoSeeder ran in production.');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('refuses to run in production', $e->getMessage());
        }

        $this->assertFalse(User::query()->where('email', 'owner@finuoso.local')->exists());
    }

    public function test_the_demo_build_may_run_it_in_production(): void
    {
        $this->app->detectEnvironment(fn () => 'production');
        config(['finuoso.demo.snapshot' => true]);

        $this->artisan('db:seed', ['--class' => DemoSeeder::class, '--force' => true]);

        $this->assertTrue(User::query()->where('email', 'owner@finuoso.local')->exists());
    }
}
