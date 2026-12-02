<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * The guided sessions (docs/mcp-rules.md, the prompts rule): each listed only
 * under the scopes its steps read, never naming a tool its connection cannot
 * call, and adding no figure of its own.
 */
class McpPromptsTest extends TestCase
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

    /** @return list<string> */
    private function prompts(string $token): array
    {
        return array_column($this->rpc('prompts/list', [], $token)->assertOk()->json('result.prompts'), 'name');
    }

    private function text(string $token, string $prompt, array $arguments = []): string
    {
        $response = $this->rpc('prompts/get', ['name' => $prompt, 'arguments' => $arguments], $token)->assertOk();
        $this->assertNull($response->json('error'), (string) $response->json('error.message'));

        return $response->json('result.messages.0.content.text');
    }

    public function test_each_prompt_is_listed_only_under_the_scopes_its_steps_read(): void
    {
        $user = User::factory()->create();

        $this->assertSame(
            ['monthly_review', 'plan_next_year', 'debt_check_in'],
            $this->prompts($this->mcpToken($user, config('finuoso.mcp.scopes'))),
        );
        $this->assertSame(['monthly_review', 'plan_next_year'], $this->prompts($this->mcpToken($user, ['read:budget'])));
        $this->assertSame(['debt_check_in'], $this->prompts($this->mcpToken($user, ['read:debts'])));
        $this->assertSame([], $this->prompts($this->mcpToken($user, ['read:dashboard'])));
    }

    public function test_a_prompt_that_is_not_listed_cannot_be_fetched(): void
    {
        $token = $this->mcpToken(User::factory()->create(), ['read:budget']);

        $this->rpc('prompts/get', ['name' => 'debt_check_in'], $token)
            ->assertStatus(400)
            ->assertJsonPath('error.message', 'Prompt [debt_check_in] not found.');
    }

    /** @return array<string, array{list<string>|null}> null: every scope offered */
    public static function grants(): array
    {
        return [
            'everything' => [null],
            'budget only' => [['read:budget']],
            'budget and goals' => [['read:budget', 'read:goals']],
            'debts only' => [['read:debts']],
        ];
    }

    /**
     * The invariant the class states: a step over a further area is written in
     * only while that scope is held, so every tool a prompt names is one this
     * same token is listed.
     */
    #[DataProvider('grants')]
    public function test_a_prompt_names_only_tools_its_connection_can_call(?array $scopes): void
    {
        $scopes ??= config('finuoso.mcp.scopes');
        $token = $this->mcpToken(User::factory()->create(), $scopes);
        $tools = array_column($this->rpc('tools/list', [], $token)->json('result.tools'), 'name');

        foreach ($this->prompts($token) as $prompt) {
            $arguments = $prompt === 'debt_check_in' ? ['monthly_amount' => '800'] : [];
            preg_match_all('/`([a-z_]+)`/', $this->text($token, $prompt, $arguments), $named);

            $this->assertNotEmpty($named[1], $prompt);
            $this->assertSame([], array_values(array_diff($named[1], $tools)), "{$prompt} under ".implode(', ', $scopes));
        }
    }

    public function test_the_monthly_review_reads_the_month_asked_for_and_adds_guidance_only_when_granted(): void
    {
        $user = User::factory()->create();

        $full = $this->text($this->mcpToken($user, config('finuoso.mcp.scopes')), 'monthly_review', ['year' => '2026', 'month' => '3']);
        $this->assertStringContainsString('Review March 2026', $full);
        $this->assertStringContainsString('`month_in_review` with year 2026 and month 3', $full);
        $this->assertStringContainsString('`follow_ups`', $full);
        $this->assertStringContainsString('not financial advice', $full);

        $budget = $this->text($this->mcpToken($user, ['read:budget']), 'monthly_review');
        $this->assertStringContainsString('the latest month I have tracked in '.now()->year, $budget);
        $this->assertStringNotContainsString('next_steps', $budget);
        $this->assertStringNotContainsString('savings_goals', $budget);
    }

    public function test_an_argument_is_validated_rather_than_clamped(): void
    {
        $token = $this->mcpToken(User::factory()->create(), ['read:budget', 'read:debts']);

        foreach ([['monthly_review', ['month' => '13']], ['plan_next_year', ['year' => '1900']], ['debt_check_in', ['monthly_amount' => 'lots']]] as [$prompt, $arguments]) {
            $this->assertNotNull(
                $this->rpc('prompts/get', ['name' => $prompt, 'arguments' => $arguments], $token)->json('error'),
                $prompt,
            );
        }
    }

    public function test_planning_reads_the_year_before_and_ends_at_finuosos_own_wizard(): void
    {
        $token = $this->mcpToken(User::factory()->create(), ['read:budget']);
        $next = now()->year + 1;

        $text = $this->text($token, 'plan_next_year');
        $this->assertStringContainsString("plan my {$next} budget", $text);
        $this->assertStringContainsString('`next_year_plan` with year '.now()->year, $text);
        $this->assertStringContainsString(route('budget.plan.start', ['year' => $next]), $text);

        $this->assertStringContainsString('`plan_accuracy` with year '.now()->year, $this->text($token, 'plan_next_year', ['year' => (string) $next]));
        $this->assertStringContainsString('`plan_accuracy` with year 2019', $this->text($token, 'plan_next_year', ['year' => '2020']));
    }

    public function test_the_debt_check_in_weighs_an_amount_only_when_given_one(): void
    {
        $token = $this->mcpToken(User::factory()->create(), ['read:debts']);

        $plain = $this->text($token, 'debt_check_in');
        $this->assertStringContainsString('Call `payment_capacity`.', $plain);
        $this->assertStringNotContainsString('debt_payoff_at', $plain);

        $weighed = $this->text($token, 'debt_check_in', ['monthly_amount' => '800']);
        $this->assertStringContainsString('`debt_payoff_at` with monthly_amount 800.00', $weighed);
        $this->assertStringContainsString('`payment_capacity` with monthly_amount 800.00', $weighed);
    }
}
