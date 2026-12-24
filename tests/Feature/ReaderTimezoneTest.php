<?php

namespace Tests\Feature;

use App\Guidance\Rules\DeferredInterestDeadlineRule;
use App\Models\Asset;
use App\Models\DebtAccount;
use App\Models\DebtPlan;
use App\Models\UserNudge;
use App\Models\UserSetting;
use App\Services\GuidanceEvaluator;
use App\Support\TrackingStart;
use App\Support\UserClock;
use App\Support\YearParam;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Symfony\Component\Finder\Finder;
use Tests\TestCase;

/**
 * The reader's-day rule (docs/architecture.md). The clock in most of these reads
 * 2027-01-01 03:00 UTC, which is still New Year's Eve in New York: the hours in
 * which the server's day, month and year are all ahead of the reader's.
 */
class ReaderTimezoneTest extends TestCase
{
    use RefreshDatabase;

    private function readerIn(?string $zone, string $utc = '2027-01-01 03:00:00')
    {
        Carbon::setTestNow(Carbon::parse($utc, 'UTC'));
        $user = $this->signIn();
        UserSetting::query()->updateOrCreate(['user_id' => $user->id], ['timezone' => $zone]);

        return tap($user)->unsetRelation('settings');
    }

    private function card($user): void
    {
        $debt = new DebtAccount(['name' => 'Card', 'balance' => 900, 'apr_pct' => 20, 'minimum_payment' => 50]);
        $debt->forceFill(['user_id' => $user->id])->save();
    }

    public function test_the_day_is_the_readers_and_compares_with_a_date_column(): void
    {
        $this->readerIn('America/New_York');

        $this->assertSame('2026-12-31 00:00:00 UTC', UserClock::today()->format('Y-m-d H:i:s e'));
        $this->assertSame(2026, YearParam::clamp(null));

        // A promo ending today is not over. A real local midnight (05:00 UTC)
        // would have said it was.
        $debt = new DebtAccount(['promo_apr_pct' => 0, 'promo_ends_on' => '2026-12-31']);
        $this->assertFalse($debt->promoExpired());
    }

    public function test_a_reader_ahead_of_the_server_is_already_in_tomorrow(): void
    {
        $this->readerIn('Pacific/Auckland', '2026-12-31 12:00:00');

        $this->assertSame('2027-01-01', UserClock::today()->toDateString());
    }

    public function test_no_zone_kept_reads_as_the_apps_own(): void
    {
        $this->readerIn(null);
        $this->assertSame('2027-01-01', UserClock::today()->toDateString());

        auth()->logout();
        $this->assertSame('UTC', UserClock::zone());
    }

    public function test_a_zone_this_server_no_longer_knows_falls_back(): void
    {
        $this->readerIn('Mars/Olympus_Mons');

        $this->assertSame('UTC', UserClock::zone());
        $this->get(route('dashboard'))->assertOk();
    }

    public function test_an_instant_prints_on_the_readers_clock(): void
    {
        $user = $this->readerIn('America/New_York');
        $plan = new DebtPlan(['name' => 'Snowball', 'strategy' => 'snowball', 'monthly_pool' => 100, 'rollover' => true]);
        $plan->forceFill(['user_id' => $user->id, 'applied_at' => now()])->save();
        $this->card($user);

        $this->get(route('debt-plans.index'))->assertOk()->assertSee('Applied Dec 31, 2026')->assertDontSee('Applied Jan 1, 2027');
        $this->assertSame('2027-01-01 03:00:00', $plan->fresh()->applied_at->format('Y-m-d H:i:s'));
    }

    public function test_dates_stamped_at_write_time_are_the_readers(): void
    {
        $user = $this->readerIn('America/New_York');
        $asset = new Asset(['name' => 'House', 'kind' => 'home', 'value' => 100]);
        $asset->forceFill(['user_id' => $user->id])->save();

        $this->assertSame('2026-12-31', $asset->fresh()->valued_on->toDateString());
    }

    public function test_applying_a_debt_plan_records_the_moment_it_happened(): void
    {
        $user = $this->readerIn('America/New_York');
        $plan = new DebtPlan(['name' => 'Snowball', 'strategy' => 'snowball', 'monthly_pool' => 100, 'rollover' => true]);
        $plan->forceFill(['user_id' => $user->id])->save();
        $this->card($user);

        $this->post(route('debt-plans.apply', $plan))->assertRedirect()->assertSessionHasNoErrors();

        // Not Dec 31 03:00, which is the reader's day joined to the app's time.
        $this->assertSame('2027-01-01 03:00:00', $plan->fresh()->applied_at->format('Y-m-d H:i:s'));
    }

    public function test_an_account_opened_near_midnight_is_tracked_from_the_readers_month(): void
    {
        $user = $this->readerIn('America/New_York');
        $user->forceFill(['created_at' => now()->subHour()])->save();

        $this->assertSame('2026-12-01', TrackingStart::for($user)->toDateString());
    }

    public function test_a_monthly_dismissal_lifts_at_the_readers_month_and_not_the_servers(): void
    {
        $user = $this->readerIn('America/New_York');
        $debt = new DebtAccount(['name' => 'Store card', 'balance' => 900, 'apr_pct' => 29.99, 'minimum_payment' => 50,
            'promo_apr_pct' => 0, 'promo_ends_on' => '2027-02-15', 'deferred_interest' => true]);
        $debt->forceFill(['user_id' => $user->id])->save();

        $rule = app(DeferredInterestDeadlineRule::class);
        $this->assertNotNull($rule->evaluate($user));
        $row = new UserNudge(['key' => $rule->key(), 'state' => UserNudge::STATE_DISMISSED]);
        $row->forceFill(['user_id' => $user->id])->save();
        UserNudge::query()->update(['updated_at' => '2026-12-20 12:00:00']);

        $guidance = app(GuidanceEvaluator::class);
        $this->assertFalse($guidance->snapshot($user)->showing()->contains('key', $rule->key()));

        // Midnight in New York, five hours after the server's.
        Carbon::setTestNow(Carbon::parse('2027-01-01 05:00:01', 'UTC'));
        $guidance->forget($user);
        $this->assertTrue($guidance->snapshot($user)->showing()->contains('key', $rule->key()));

        // Columns stay in the app's zone whatever clock the cadence was read on.
        $this->assertSame('2027-01-01 05:00:01', UserNudge::query()->where('key', $rule->key())->first()->last_shown_at->format('Y-m-d H:i:s'));
    }

    public function test_a_date_only_field_refuses_the_readers_tomorrow(): void
    {
        $this->readerIn('America/New_York');

        $this->put(route('situation.update'), ['facts' => ['birth_date'], 'birth_date' => '2026-12-31'])->assertSessionHasErrors('birth_date');
    }

    public function test_the_browser_fills_a_blank_once_and_never_moves_a_zone_already_kept(): void
    {
        $user = $this->signIn();
        $this->get(route('dashboard'))->assertSee('data-timezone-url', false);

        $this->putJson(route('settings.timezone.detect'), ['timezone' => 'America/Chicago'])
            ->assertOk()->assertExactJson(['timezone' => 'America/Chicago']);
        $this->putJson(route('settings.timezone.detect'), ['timezone' => 'Europe/Paris'])
            ->assertOk()->assertExactJson(['timezone' => 'America/Chicago']);

        $this->assertSame('America/Chicago', $user->fresh()->settings->timezone);
        $this->get(route('dashboard'))->assertDontSee('data-timezone-url', false);
    }

    public function test_a_made_up_zone_is_refused_and_an_old_spelling_is_not(): void
    {
        $user = $this->signIn();
        $this->putJson(route('settings.timezone.detect'), ['timezone' => 'Mars/Base'])->assertStatus(422);
        $this->putJson(route('settings.timezone.detect'), ['timezone' => 'Asia/Calcutta'])->assertOk();

        $this->assertSame('Asia/Calcutta', $user->fresh()->settings->timezone);
        $this->get(route('settings.general'))->assertSee('<option value="Asia/Calcutta" selected', false);
    }

    public function test_settings_changes_the_zone_and_saving_anything_else_leaves_it_alone(): void
    {
        $user = $this->signIn();
        $general = ['landing_page' => 'dashboard', 'accounts_enabled' => true, 'cash_flow_terms' => 'cash_in_out'];

        $this->putJson(route('settings.general.update'), $general)->assertOk()->assertJson(['timezone' => null]);
        $this->putJson(route('settings.general.update'), $general + ['timezone' => 'America/Denver'])->assertOk();
        $this->putJson(route('settings.general.update'), $general)->assertOk()->assertJson(['timezone' => 'America/Denver']);

        $this->assertSame('America/Denver', $user->fresh()->settings->timezone);
    }

    /**
     * The rule has no other enforcement: the server's day is one word away in
     * any new class, and it looks right everywhere but in the evening.
     */
    public function test_nothing_a_reader_sees_asks_the_server_what_day_it_is(): void
    {
        // Operators' own clocks: the status page, its counters, the backup
        // checks and the alerts say "UTC" where they print. Bank sync's windows
        // are asked of a provider, not of a reader, and so are an adapter's own.
        $operators = ['Console/Commands', 'Listeners', 'Services/StatusReporter.php', 'Services/AuthEventCounter.php',
            'Services/BackupInspector.php', 'Services/ThrottleStrikes.php', 'BankSync/BankSyncer.php', 'BankSync/Providers/',
            'Support/UserClock.php'];
        $serverDay = '/(?<!UserClock::)\btoday\(\)|\bnow\(\)->(year|month|day|format|toDateString|startOf(Day|Month|Year)|subMonthNoOverflow)\b|[^\w>]date\(\'[YmndjFM]/';

        $found = [];
        foreach ([app_path(), resource_path('views')] as $root) {
            foreach (Finder::create()->files()->in($root)->name('*.php')->notPath(['emails', 'vendor']) as $file) {
                if (array_filter($operators, fn ($path) => str_starts_with($file->getRelativePathname(), $path)) !== []) {
                    continue;
                }
                foreach (explode("\n", $file->getContents()) as $n => $line) {
                    // The copyright line is a fact about the calendar, not about a
                    // reader; mktime() names a month rather than asking for one.
                    if (preg_match($serverDay, $line) && ! preg_match('/^\s*(\*|\/\/)|&copy;|mktime/', $line)) {
                        $found[] = $file->getRelativePathname().':'.($n + 1).' '.trim($line);
                    }
                }
            }
        }

        $this->assertSame([], $found, 'Use App\Support\UserClock for a reader\'s day (the reader\'s-day rule).');
    }
}
