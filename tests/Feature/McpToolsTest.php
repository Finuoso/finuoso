<?php

namespace Tests\Feature;

use App\Mcp\Servers\FinuosoServer;
use App\Mcp\Tools\ReadTool;
use App\Models\DebtAccount;
use App\Models\EnactmentItem;
use App\Models\RetirementAccount;
use App\Models\RetirementPlan;
use App\Models\SavingsGoal;
use App\Models\User;
use App\Services\RetirementProjector;
use App\Support\Money;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use ReflectionClass;
use Tests\TestCase;

/**
 * The planning tools an assistant reads over MCP (docs/mcp-rules.md): every
 * one gated by its own scope and, for an optional tool, by the user's module,
 * and each answering with a restated value object for its owner only.
 * McpTest covers the door itself — authorization, audience, the snapshot.
 */
class McpToolsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config(['finuoso.mcp.enabled' => true]);
    }

    private function rpc(string $method, array $params, string $token): TestResponse
    {
        app('auth')->forgetGuards();

        return $this->withHeaders(['Authorization' => 'Bearer '.$token])
            ->postJson('/mcp', ['jsonrpc' => '2.0', 'id' => 1, 'method' => $method, 'params' => $params]);
    }

    /** @return list<string> tool names listed to this token */
    private function listed(string $token): array
    {
        return array_column($this->rpc('tools/list', [], $token)->assertOk()->json('result.tools'), 'name');
    }

    /** @return array<string, mixed> the tool's structured result, asserted not to be an error */
    protected function tool(User $user, string $tool, array $arguments = [], ?array $scopes = null): array
    {
        $token = $this->mcpToken($user, $scopes ?? config('finuoso.mcp.scopes'));
        $result = $this->rpc('tools/call', ['name' => $tool, 'arguments' => $arguments], $token)->assertOk()->json('result');
        $this->assertFalse($result['isError'] ?? false, $result['content'][0]['text'] ?? '');

        return $result['structuredContent'];
    }

    /** @return array<string, mixed> the error text of a tool call that answered isError */
    protected function toolError(User $user, string $tool, array $arguments = []): string
    {
        $token = $this->mcpToken($user, config('finuoso.mcp.scopes'));
        $result = $this->rpc('tools/call', ['name' => $tool, 'arguments' => $arguments], $token)->assertOk()->json('result');
        $this->assertTrue($result['isError'] ?? false, 'expected an error');

        return $result['content'][0]['text'];
    }

    /** @return list<class-string<ReadTool>> */
    private function readTools(): array
    {
        $tools = (new ReflectionClass(FinuosoServer::class))->getProperty('tools')->getDefaultValue();

        return array_values(array_filter($tools, fn (string $class) => is_subclass_of($class, ReadTool::class)));
    }

    public function test_every_planning_tool_is_read_only_offered_and_hidden_without_its_scope(): void
    {
        $user = User::factory()->create();
        $everything = $this->mcpToken($user, config('finuoso.mcp.scopes'));
        $listed = collect($this->rpc('tools/list', [], $everything)->json('result.tools'))->keyBy('name');

        $this->assertNotEmpty($this->readTools());
        foreach ($this->readTools() as $class) {
            $tool = app($class);
            $name = $tool->name();

            $this->assertContains($class::SCOPE, config('finuoso.mcp.scopes'), "{$name}'s scope is offered to assistants");
            $this->assertArrayHasKey($class::SCOPE, config('finuoso.api.scopes'), "{$name}'s scope has consent words");
            $this->assertTrue($listed->has($name), "{$name} is listed with every scope");
            $this->assertSame(
                ['title' => $tool->title(), 'readOnlyHint' => true, 'destructiveHint' => false, 'idempotentHint' => true, 'openWorldHint' => false],
                $listed[$name]['annotations'],
            );
            $this->assertArrayHasKey('outputSchema', $listed[$name], "{$name} declares its output");
            // A description states what the tool returns; it never addresses the model.
            $this->assertDoesNotMatchRegularExpression('/\b(you should|you must|always call|use this tool)\b/i', $tool->description());

            $others = array_values(array_diff(config('finuoso.mcp.scopes'), [$class::SCOPE]));
            $without = $this->mcpToken($user, $others);
            $this->assertNotContains($name, $this->listed($without), $name.' is hidden without '.$class::SCOPE);
            $this->rpc('tools/call', ['name' => $name, 'arguments' => []], $without)
                ->assertStatus(400)
                ->assertJsonPath('error.message', "Tool [{$name}] not found.");
        }
    }

    public function test_a_module_tool_is_hidden_while_the_user_has_that_module_off(): void
    {
        $user = User::factory()->coreOnly()->create();
        $listed = $this->listed($this->mcpToken($user, config('finuoso.mcp.scopes')));

        foreach ($this->readTools() as $class) {
            if ($class::MODULE !== null) {
                $this->assertNotContains(app($class)->name(), $listed, $class.' while '.$class::MODULE.' is off');
            }
        }
    }

    public function test_next_steps_reads_what_the_phone_reads(): void
    {
        $user = User::factory()->create();
        [, $phone] = $this->apiToken($user, ['read:guidance']);

        $steps = $this->tool($user, 'next_steps');

        app('auth')->forgetGuards();
        $this->assertSame(
            $this->withHeader('Authorization', 'Bearer '.$phone)->getJson('/api/v1/guidance')->json('data'),
            $steps,
            'the phone and the assistant read one field list',
        );
        $this->assertTrue($steps['enabled']);
    }

    public function test_savings_goals_carry_pace_and_progress_for_the_owner_only(): void
    {
        $user = User::factory()->create();
        SavingsGoal::factory()->for($user)->create([
            'name' => 'Car', 'target_amount' => 1200, 'current_amount' => 300,
            'started_on' => now()->subMonths(6)->toDateString(), 'target_date' => now()->addMonths(3)->toDateString(),
        ]);
        SavingsGoal::factory()->for(User::factory())->create(['name' => 'Someone else']);

        $data = $this->tool($user, 'savings_goals');

        $this->assertSame(['Car'], array_column($data['goals'], 'name'));
        $car = $data['goals'][0];
        $this->assertSame('300.00', $car['saved']);
        $this->assertSame(25.0, (float) $car['progress_pct']);
        $this->assertSame('300.00', $car['monthly_needed'], '900 left over three months');
        $this->assertFalse($car['ongoing']);
        $this->assertSame([], $data['finished']);
    }

    public function test_retirement_outlook_is_null_without_a_situation_and_restates_the_projector(): void
    {
        $user = User::factory()->create();
        $this->assertNull($this->tool($user, 'retirement_outlook')['outlook']);

        $plan = RetirementPlan::factory()->for($user)->create([
            'birth_date' => now()->subYears(40)->toDateString(), 'retirement_spend_monthly' => 4000,
        ]);
        RetirementAccount::factory()->for($user)->create(['balance' => 100000, 'monthly_contribution' => 500, 'employer_match_monthly' => 0, 'expected_return_pct' => 6]);

        $outlook = $this->tool($user, 'retirement_outlook')['outlook'];

        $this->actingAs($user);
        $expected = app(RetirementProjector::class)->outlook($plan->fresh(), RetirementAccount::forUser()->get(), collect());
        $this->assertSame(Money::plain($expected->projectedPot), $outlook['projected_pot']);
        $this->assertSame($expected->status(), $outlook['status']);
        $this->assertSame('500.00', $outlook['monthly_contribution']);
        $this->assertSame('4000.00', $outlook['retirement_spend_monthly']);
    }

    public function test_the_retirement_what_if_moves_copies_and_writes_nothing(): void
    {
        $user = User::factory()->create();
        RetirementPlan::factory()->for($user)->create([
            'birth_date' => now()->subYears(40)->toDateString(), 'retirement_spend_monthly' => 4000,
        ]);
        RetirementAccount::factory()->for($user)->create(['name' => '401(k)', 'balance' => 50000, 'monthly_contribution' => 300, 'employer_match_monthly' => 0]);
        RetirementAccount::factory()->for($user)->create(['name' => 'IRA', 'balance' => 50000, 'monthly_contribution' => 100, 'employer_match_monthly' => 0]);
        $before = [DB::table('retirement_plans')->get()->toArray(), DB::table('retirement_accounts')->get()->toArray()];

        $data = $this->tool($user, 'retirement_outlook_at', ['monthly_contribution' => 1000, 'retirement_spend_monthly' => 3000]);

        $this->assertSame('400.00', $data['current']['monthly_contribution']);
        $this->assertSame('1000.00', $data['what_if']['monthly_contribution']);
        $this->assertSame('3000.00', $data['what_if']['retirement_spend_monthly']);
        $this->assertGreaterThan((float) $data['current']['projected_pot'], (float) $data['what_if']['projected_pot']);
        $this->assertEquals($before, [DB::table('retirement_plans')->get()->toArray(), DB::table('retirement_accounts')->get()->toArray()]);

        $this->assertStringContainsString('monthly contribution', $this->toolError($user, 'retirement_outlook_at', []));
    }

    public function test_debt_overview_projects_the_current_course_over_open_debts(): void
    {
        $user = User::factory()->create();
        $this->assertNull($this->tool($user, 'debt_overview')['overview']);

        DebtAccount::factory()->for($user)->create(['name' => 'Visa', 'balance' => 3000, 'apr_pct' => 24, 'minimum_payment' => 90]);
        DebtAccount::factory()->for($user)->create(['name' => 'Car', 'balance' => 8000, 'apr_pct' => 5, 'minimum_payment' => 250]);
        DebtAccount::factory()->for(User::factory())->create(['name' => 'Not yours']);

        $overview = $this->tool($user, 'debt_overview')['overview'];

        $this->assertSame(['Visa', 'Car'], array_column($overview['debts'], 'name'));
        $this->assertTrue($overview['course']['pays_off']);
        $this->assertSame('340.00', $overview['course']['minimum_monthly']);
        // In the order they clear: on minimums alone the small car payment's
        // loan goes first, and the list says when, not which is attacked.
        $months = array_column($overview['course']['payoff_order'], 'month');
        $this->assertSame(['Car', 'Visa'], array_column($overview['course']['payoff_order'], 'name'));
        $this->assertSame($months, collect($months)->sort()->values()->all());
    }

    public function test_the_debt_what_if_pays_off_sooner_and_writes_nothing(): void
    {
        $user = User::factory()->create();
        DebtAccount::factory()->for($user)->create(['name' => 'Visa', 'balance' => 3000, 'apr_pct' => 24, 'minimum_payment' => 90]);
        $before = DB::table('debt_plan_settings')->get()->toArray();

        $data = $this->tool($user, 'debt_payoff_at', ['monthly_amount' => 500]);

        $this->assertSame('500.00', $data['what_if']['monthly_amount']);
        $this->assertLessThan($data['current']['months'], $data['what_if']['months']);
        $this->assertLessThan((float) $data['current']['total_interest'], (float) $data['what_if']['total_interest']);
        $this->assertEquals($before, DB::table('debt_plan_settings')->get()->toArray());

        // Under the minimums, the engine's own floor applies and says so.
        $floored = $this->tool($user, 'debt_payoff_at', ['monthly_amount' => 10]);
        $this->assertSame('90.00', $floored['what_if']['monthly_amount']);
    }

    public function test_follow_ups_are_grouped_by_what_produced_them_and_done_ones_counted(): void
    {
        $user = User::factory()->create();
        $other = User::factory()->create();
        $make = fn (User $owner, array $extra) => EnactmentItem::query()->forceCreate([
            'user_id' => $owner->id,
            'source_type' => EnactmentItem::SOURCE_DEBT_PLAN,
            'source_id' => 7,
            'source_label' => 'Avalanche plus',
            'kind' => 'change_payment',
            'subject' => 'Visa',
            'title' => 'Call Visa',
            'applied_at' => now()->subDay(),
            'sort_order' => 1,
            ...$extra,
        ]);
        $make($user, ['title' => 'Call Visa']);
        $make($user, ['title' => 'Set up autopay', 'sort_order' => 2]);
        $make($user, ['title' => 'Old task', 'completed_at' => now()]);
        $make($other, ['title' => 'Not yours']);

        $data = $this->tool($user, 'follow_ups');

        $this->assertCount(1, $data['batches']);
        $this->assertSame('Avalanche plus', $data['batches'][0]['source_name']);
        $this->assertSame(['Call Visa', 'Set up autopay'], array_column($data['batches'][0]['items'], 'title'));
        $this->assertSame(1, $data['done_count']);
    }
}
