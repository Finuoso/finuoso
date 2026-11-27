<?php

namespace Tests\Feature;

use App\Enums\BudgetAmountDisplay;
use App\Models\User;
use App\Models\UserSetting;
use App\Support\ViewPreference;
use Illuminate\Foundation\Testing\RefreshDatabase;
use InvalidArgumentException;
use Tests\TestCase;

/**
 * The registry itself. The HTTP endpoint is covered in SettingsTest; this is
 * about what the rest of the app reads.
 */
class ViewPreferenceTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();
        $this->user = $this->signIn();
    }

    /** A user who has never touched a toggle has no row at all, and still reads every default. */
    public function test_every_key_falls_back_to_its_default_with_no_row(): void
    {
        $this->assertSame(0, UserSetting::count());

        foreach (ViewPreference::KEYS as $key => $default) {
            $this->assertSame($default, ViewPreference::get($key), $key);
        }
    }

    public function test_all_resolves_every_key_in_one_go(): void
    {
        $this->assertSame(array_keys(ViewPreference::KEYS), array_keys(ViewPreference::all()));
        $this->assertSame(BudgetAmountDisplay::Annual, ViewPreference::all()['budget.amount_display']);
    }

    public function test_a_stored_value_wins_over_the_default(): void
    {
        $this->store(['budget.show_prev_year' => true, 'budget.amount_display' => 'monthly']);

        $this->assertTrue(ViewPreference::get('budget.show_prev_year'));
        $this->assertSame(BudgetAmountDisplay::Monthly, ViewPreference::get('budget.amount_display'));
        // Untouched keys are unaffected.
        $this->assertTrue(ViewPreference::get('budget.show_groups'));
    }

    /**
     * A key whose enum later loses a case must not 500 every page that reads it,
     * so an unrecognized stored value reads as the default.
     */
    public function test_an_unrecognised_stored_value_reads_as_the_default(): void
    {
        $this->store(['budget.amount_display' => 'fortnightly']);

        $this->assertSame(BudgetAmountDisplay::Annual, ViewPreference::get('budget.amount_display'));
    }

    /** A value left behind by a removed key is simply never read again. */
    public function test_an_orphaned_stored_key_is_ignored(): void
    {
        $this->store(['budget.show_unicorns' => true, 'budget.show_groups' => false]);

        $this->assertFalse(ViewPreference::get('budget.show_groups'));
        $this->assertSame(array_keys(ViewPreference::KEYS), array_keys(ViewPreference::all()));
    }

    public function test_an_unknown_key_throws(): void
    {
        $this->expectException(InvalidArgumentException::class);

        ViewPreference::get('budget.show_unicorns');
    }

    /**
     * Console commands and guest error pages render views that read these, and
     * every one of them wants the default rather than an exception — the latitude
     * CurrentUser::cashFlowTerms() already takes.
     */
    public function test_it_answers_with_defaults_when_nobody_is_signed_in(): void
    {
        auth()->logout();

        $this->assertTrue(ViewPreference::get('budget.show_groups'));
        $this->assertSame(BudgetAmountDisplay::Annual, ViewPreference::get('budget.amount_display'));
    }

    /**
     * The planner's and the report's amount units are separate keys on purpose —
     * a monthly-average report does not mean the planner's inputs switch units.
     */
    public function test_the_report_amount_display_is_independent_of_the_planners(): void
    {
        $this->store(['report.amount_display' => 'monthly']);

        $this->assertSame(BudgetAmountDisplay::Monthly, ViewPreference::get('report.amount_display'));
        $this->assertSame(BudgetAmountDisplay::Annual, ViewPreference::get('budget.amount_display'));
    }

    /** The key decides the rule, which is the whole reason the registry is typed. */
    public function test_the_rule_follows_the_default_type(): void
    {
        $this->assertSame(['required', 'boolean'], ViewPreference::rule('budget.show_groups'));
        $this->assertNotSame(['required', 'boolean'], ViewPreference::rule('budget.amount_display'));
    }

    /** Nothing but scalars reaches the JSON column. */
    public function test_normalize_produces_a_storable_scalar(): void
    {
        $this->assertSame('monthly', ViewPreference::normalize('budget.amount_display', 'monthly'));
        $this->assertFalse(ViewPreference::normalize('budget.show_groups', false));
        $this->assertTrue(ViewPreference::normalize('budget.show_groups', 1));
    }

    /** @param  array<string, mixed>  $preferences */
    private function store(array $preferences): void
    {
        $settings = UserSetting::query()->firstOrNew(['user_id' => $this->user->id]);
        $settings->view_preferences = $preferences;
        $settings->save();
        $this->user->setRelation('settings', $settings);
    }
}
