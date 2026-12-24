<?php

namespace Tests\Feature;

use App\Dashboard\WidgetRegistry;
use App\Enums\GoalTargetSource;
use App\Explain\ExplainRegistry;
use App\Guidance\GuidanceRegistry;
use App\Help\HelpRegistry;
use App\Models\DashboardWidget;
use App\Models\HealthComparison;
use App\Models\InsuranceScenario;
use App\Models\SavingsGoal;
use App\Models\User;
use App\Models\UserModule;
use App\Modules\ModuleRegistry;
use App\Services\GoalTargetEstimator;
use App\Support\FirstRunSetup;
use App\Support\UserDataManifest;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * The module rule (docs/module-rules.md), pinned over every surface an optional
 * tool reaches: its routes, the nav, the three registries, the savings-goal source
 * that reads from it, the Tools tab, and the two layers that decide it is on.
 */
class ModuleTest extends TestCase
{
    use RefreshDatabase;

    private function coreOnlyUser(): User
    {
        return $this->signIn(User::factory()->coreOnly()->create());
    }

    public function test_a_core_only_account_cannot_reach_either_insurance_tool(): void
    {
        $user = $this->coreOnlyUser();
        $scenario = InsuranceScenario::factory()->create(['user_id' => $user->id]);
        $comparison = HealthComparison::factory()->create(['user_id' => $user->id]);

        $this->get('/life-insurance')->assertNotFound();
        $this->get("/life-insurance/{$scenario->id}/needs")->assertNotFound();
        $this->get('/insurance-policy-plans')->assertNotFound();
        $this->post('/insurance-scenarios', ['name' => 'X'])->assertNotFound();
        $this->get('/health-insurance')->assertNotFound();
        $this->get("/health-insurance/{$comparison->id}/plans")->assertNotFound();
        $this->get('/giving')->assertNotFound();
        $this->get('/giving/2026/causes')->assertNotFound();
        $this->post('/giving-causes', ['name' => 'X', 'kind' => 'charity'])->assertNotFound();
        $this->get('/investment-performance')->assertNotFound();
        $this->post('/performance-accounts', ['name' => 'X'])->assertNotFound();

        $this->get('/dashboard')->assertOk()
            ->assertDontSee('href="'.route('life-insurance.index').'"', false)
            ->assertDontSee('href="'.route('health-insurance.index').'"', false)
            ->assertDontSee('href="'.route('giving.index').'"', false)
            ->assertDontSee('href="'.route('investment-performance.index').'"', false);
    }

    public function test_giving_is_built_on_the_contract_and_releases_nothing(): void
    {
        $user = $this->coreOnlyUser();
        $module = app(ModuleRegistry::class)->get('giving');

        // The core never reads giving, so turning it off has nothing to release.
        $this->assertSame([], $module->linkedRecords($user));
        $this->assertTrue(app(HelpRegistry::class)->has($module->helpKey()));

        $this->put('/settings/tools/giving', ['enabled' => 1])->assertRedirect('/settings/tools');
        $this->get('/giving')->assertOk();
        $this->get('/dashboard')->assertSee('href="'.route('giving.index').'"', false);
    }

    public function test_investment_performance_is_built_on_the_contract_and_releases_nothing(): void
    {
        $user = $this->coreOnlyUser();
        $module = app(ModuleRegistry::class)->get('investment-performance');

        // Nothing in the core reads it, so turning it off has nothing to release.
        $this->assertSame([], $module->linkedRecords($user));
        $this->assertTrue(app(HelpRegistry::class)->has($module->helpKey()));

        $this->put('/settings/tools/investment-performance', ['enabled' => 1])->assertRedirect('/settings/tools');
        $this->get('/investment-performance')->assertOk();
        $this->get('/dashboard')->assertSee('href="'.route('investment-performance.index').'"', false);
    }

    public function test_turning_a_tool_on_opens_its_pages_and_its_nav_entry(): void
    {
        $user = $this->coreOnlyUser();

        $this->get('/settings/tools')->assertOk()
            ->assertSee('Life Insurance')->assertSee('Health Insurance')->assertSee('Turn on');

        $this->put('/settings/tools/life-insurance', ['enabled' => 1])
            ->assertRedirect('/settings/tools');

        $this->assertTrue(UserModule::query()->where('user_id', $user->id)->where('module', 'life-insurance')->exists());
        $this->get('/life-insurance')->assertOk();
        $this->get('/dashboard')->assertSee('href="'.route('life-insurance.index').'"', false);
        $this->get('/health-insurance')->assertNotFound();
    }

    public function test_turning_a_tool_off_hides_it_and_keeps_everything_in_it(): void
    {
        $user = $this->signIn();
        $scenario = InsuranceScenario::factory()->create(['user_id' => $user->id]);
        $widget = DashboardWidget::factory()->create(['user_id' => $user->id, 'type' => 'life-insurance']);

        $this->put('/settings/tools/life-insurance', ['enabled' => 0])->assertRedirect('/settings/tools');
        $user->unsetRelation('modules');

        $this->get('/life-insurance')->assertNotFound();
        $this->assertModelExists($scenario);
        $this->assertModelExists($widget);

        // Filtered, never removed: the complete maps still resolve the keys.
        $this->assertArrayNotHasKey('life-insurance', app(WidgetRegistry::class)->available());
        $this->assertArrayHasKey('life-insurance', app(WidgetRegistry::class)->all());
        foreach (['insurance-no-insured', 'insurance-underinsured', 'insurance-coverage-runs-out'] as $rule) {
            $this->assertArrayNotHasKey($rule, app(GuidanceRegistry::class)->available());
        }
        $this->assertArrayNotHasKey('insurance.needed', app(ExplainRegistry::class)->available());
        $this->assertArrayHasKey('health.care-cost', app(ExplainRegistry::class)->available());
        $this->getJson('/explain/insurance.needed')->assertNotFound();

        // And back on: the same scenario, the same widget row.
        $this->put('/settings/tools/life-insurance', ['enabled' => 1]);
        $user->unsetRelation('modules');
        $this->get("/life-insurance/{$scenario->id}")->assertOk();
        $this->assertArrayHasKey('life-insurance', app(WidgetRegistry::class)->available());
    }

    public function test_the_insurance_goal_source_follows_the_tool(): void
    {
        $user = $this->coreOnlyUser();
        $scenario = InsuranceScenario::factory()->create(['user_id' => $user->id]);

        $this->assertNotContains(GoalTargetSource::InsuranceGap, GoalTargetSource::available());
        $this->getJson('/savings-goals/target-estimate?target_source=insurance_gap&target_params[scenario_id]='.$scenario->id)
            ->assertNotFound();
        $this->post('/savings-goals', [
            'name' => 'Self-insure',
            'target_amount' => 1000,
            'target_source' => 'insurance_gap',
            'target_params' => ['scenario_id' => $scenario->id],
            'started_on' => now()->toDateString(),
        ])->assertSessionHasErrors('target_source');
    }

    public function test_turning_life_insurance_off_releases_a_goal_that_reads_from_it(): void
    {
        $user = $this->signIn();
        $goal = SavingsGoal::factory()->create([
            'user_id' => $user->id,
            'target_amount' => 25000,
            'target_source' => GoalTargetSource::InsuranceGap,
            'target_derivation' => ['params' => ['scenario_id' => 1]],
        ]);

        $this->get('/settings/tools')->assertSee('Release and turn off')->assertSee($goal->name);

        // Refused without the confirm's flag — the server half of the modal.
        $this->from('/settings/tools')->put('/settings/tools/life-insurance', ['enabled' => 0])
            ->assertSessionHasErrors('enabled');
        $this->assertTrue($user->modules()->where('module', 'life-insurance')->exists());

        $this->put('/settings/tools/life-insurance', ['enabled' => 0, 'release_links' => 1])
            ->assertRedirect('/settings/tools');

        $goal->refresh();
        $this->assertNull($goal->target_source);
        $this->assertNull($goal->target_derivation);
        $this->assertEquals(25000, (float) $goal->target_amount);
    }

    public function test_a_tool_the_instance_does_not_offer_is_off_for_everyone(): void
    {
        config(['finuoso.modules.offered' => ['health-insurance']]);
        $user = $this->signIn();
        $goal = SavingsGoal::factory()->create([
            'user_id' => $user->id,
            'target_source' => GoalTargetSource::InsuranceGap,
            'target_derivation' => ['params' => ['scenario_id' => 1]],
        ]);

        $this->get('/life-insurance')->assertNotFound();
        $this->get('/health-insurance')->assertOk();
        $this->get('/settings/tools')->assertDontSee('Life Insurance')->assertSee('Health Insurance');
        $this->put('/settings/tools/life-insurance', ['enabled' => 1])->assertNotFound();

        // Its row is left alone, and a recipe reading from it freezes.
        $this->assertTrue($user->modules()->where('module', 'life-insurance')->exists());
        $this->assertNull(app(GoalTargetEstimator::class)->refresh($goal));
        $this->put("/savings-goals/{$goal->id}/target")->assertNotFound();
    }

    public function test_financial_planning_ends_with_manage_tools(): void
    {
        $this->coreOnlyUser();
        $link = 'href="'.route('settings.tools').'">Manage Tools</a>';

        $this->get('/dashboard')->assertSee($link, false);

        // Nothing to manage on an install that offers no tools.
        config(['finuoso.modules.offered' => []]);
        $this->get('/dashboard')->assertDontSee('Manage Tools');
    }

    public function test_offered_parses_the_operator_list(): void
    {
        $registry = app(ModuleRegistry::class);

        config(['finuoso.modules.offered' => null]);
        $this->assertSame(['life-insurance', 'health-insurance', 'giving', 'investment-performance'], array_keys($registry->offered()));

        config(['finuoso.modules.offered' => ['health-insurance', 'no-such-tool']]);
        $this->assertSame(['health-insurance'], array_keys($registry->offered()));

        config(['finuoso.modules.offered' => []]);
        $this->assertSame([], $registry->offered());
    }

    public function test_a_real_sign_up_starts_with_the_core_only(): void
    {
        $this->post('/setup', [
            'setup_code' => FirstRunSetup::code(),
            'name' => 'Pat Owner',
            'email' => 'pat@example.com',
            'password' => 'correct-horse-battery',
            'password_confirmation' => 'correct-horse-battery',
        ])->assertRedirect();

        $user = User::query()->where('email', 'pat@example.com')->firstOrFail();
        $this->assertSame([], $user->enabledModuleKeys());
    }

    public function test_the_migration_gives_every_existing_account_both_tools(): void
    {
        $migration = require database_path('migrations/2026_11_28_000002_create_user_modules_table.php');
        $migration->down();

        $id = DB::table('users')->insertGetId([
            'name' => 'Existing', 'email' => 'old@example.com', 'password' => 'x',
            'created_at' => now(), 'updated_at' => now(),
        ]);

        $migration->up();

        $this->assertTrue(Schema::hasTable('user_modules'));
        $this->assertEqualsCanonicalizing(
            ['life-insurance', 'health-insurance'],
            DB::table('user_modules')->where('user_id', $id)->pluck('module')->all(),
        );
    }

    public function test_the_data_export_carries_a_tool_that_is_off(): void
    {
        $user = $this->coreOnlyUser();
        InsuranceScenario::factory()->create(['user_id' => $user->id]);
        $sections = UserDataManifest::sections($user);

        // Turning a tool off hides it; it never takes the user's data out of
        // their own copy of it.
        $this->assertSame(0, $sections['tools']->query->count());
        $this->assertSame(1, InsuranceScenario::query()->where('user_id', $user->id)->count());
        $this->assertContains('insurance_scenarios', array_map(fn ($s) => $s->table(), $sections));
    }
}
