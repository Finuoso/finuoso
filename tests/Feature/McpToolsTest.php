<?php

namespace Tests\Feature;

use App\Mcp\Servers\FinuosoServer;
use App\Mcp\Tools\ReadTool;
use App\Models\EnactmentItem;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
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
