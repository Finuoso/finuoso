<?php

namespace Tests\Feature;

use App\Enums\ClientAudience;
use App\Mcp\Tools\FinancialSnapshot;
use App\Models\SavingsGoal;
use App\Models\User;
use App\Services\ConnectedApps;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Laravel\Passport\ClientRepository;
use Laravel\Passport\Passport;
use Tests\TestCase;

/**
 * The MCP server as an assistant meets it: the gate, the discovery documents,
 * self-registration and the audience it stamps, the two doors refusing each
 * other's tokens, and a tool listed and answered only under its scope.
 * ROADMAP "LLM access"; the spike that settles its authorization questions.
 */
class McpTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config(['finuoso.mcp.enabled' => true]);
    }

    /**
     * A token whose client registered for `/mcp`. Minted through a personal
     * access client, as apiToken() does, re-marked to the MCP audience; the
     * older clients are aged first because Passport mints with the latest.
     */
    private function mcpToken(User $user, array $scopes = [FinancialSnapshot::SCOPE]): string
    {
        Passport::client()->newQuery()->update(['created_at' => now()->subHour()]);
        $client = app(ClientRepository::class)->createPersonalAccessGrantClient('Assistant', 'users');
        $client->forceFill(['audience' => ClientAudience::Mcp->value])->save();

        $token = $user->createToken('assistant', $scopes)->accessToken;
        app('auth')->forgetGuards();

        return $token;
    }

    private function rpc(string $method, array $params = [], ?string $token = null): TestResponse
    {
        app('auth')->forgetGuards();

        return $this->withHeaders($token === null ? [] : ['Authorization' => 'Bearer '.$token])
            ->postJson('/mcp', ['jsonrpc' => '2.0', 'id' => 1, 'method' => $method, 'params' => $params]);
    }

    public function test_the_gate_off_answers_404_everywhere_before_reading_a_token(): void
    {
        config(['finuoso.mcp.enabled' => false]);
        $token = $this->mcpToken(User::factory()->create());

        $this->rpc('tools/list', token: $token)->assertNotFound();
        $this->getJson('/.well-known/oauth-protected-resource/mcp')->assertNotFound();
        $this->getJson('/.well-known/oauth-authorization-server')->assertNotFound();
        $this->postJson('/oauth/register', ['redirect_uris' => ['https://claude.ai/api/mcp/auth_callback']])
            ->assertNotFound();
    }

    public function test_discovery_offers_our_read_scopes_not_the_packages_single_one(): void
    {
        $this->getJson('/.well-known/oauth-protected-resource/mcp')
            ->assertOk()
            ->assertJsonPath('resource', url('/mcp'))
            ->assertJsonPath('authorization_servers', [url('/')])
            ->assertJsonPath('scopes_supported', ['read:dashboard']);

        $this->getJson('/.well-known/oauth-authorization-server')
            ->assertOk()
            ->assertJsonPath('authorization_endpoint', route('passport.authorizations.authorize'))
            ->assertJsonPath('token_endpoint', route('passport.token'))
            ->assertJsonPath('registration_endpoint', route('mcp.register'))
            ->assertJsonPath('code_challenge_methods_supported', ['S256'])
            ->assertJsonPath('scopes_supported', ['read:dashboard']);
    }

    public function test_no_token_is_401_pointing_at_our_metadata(): void
    {
        $this->rpc('tools/list')
            ->assertUnauthorized()
            ->assertHeader('WWW-Authenticate', 'Bearer realm="mcp", resource_metadata="'.url('/.well-known/oauth-protected-resource/mcp').'"');
    }

    public function test_registration_creates_a_public_client_stamped_for_mcp(): void
    {
        $response = $this->postJson('/oauth/register', [
            'client_name' => 'Claude',
            'redirect_uris' => ['https://claude.ai/api/mcp/auth_callback'],
        ])->assertCreated()->assertJsonPath('token_endpoint_auth_method', 'none');

        $client = Passport::client()->newQuery()->findOrFail($response->json('client_id'));
        $this->assertSame(ClientAudience::Mcp->value, $client->audience);
        $this->assertSame('Claude', $client->name);
        $this->assertNull($client->secret);
    }

    public function test_registration_admits_loopback_and_refuses_an_unlisted_redirect(): void
    {
        $this->postJson('/oauth/register', ['redirect_uris' => ['http://localhost:53117/callback']])
            ->assertCreated();

        $this->postJson('/oauth/register', ['redirect_uris' => ['https://evil.example/callback']])
            ->assertStatus(400)
            ->assertJsonPath('error', 'invalid_redirect_uri');
    }

    public function test_each_door_refuses_the_other_doors_token(): void
    {
        [$user, $phone] = $this->apiToken(scopes: ['read:dashboard']);
        $assistant = $this->mcpToken($user);

        $this->rpc('tools/list', token: $phone)->assertUnauthorized()->assertJsonPath('code', 'invalid_token');

        app('auth')->forgetGuards();
        $this->withHeader('Authorization', 'Bearer '.$assistant)->getJson('/api/v1/glance')
            ->assertUnauthorized()->assertJsonPath('code', 'invalid_token');

        app('auth')->forgetGuards();
        $this->withHeader('Authorization', 'Bearer '.$phone)->getJson('/api/v1/glance')->assertOk();
    }

    public function test_the_snapshot_is_listed_read_only_under_its_scope_and_hidden_without_it(): void
    {
        $user = User::factory()->create();

        $tools = $this->rpc('tools/list', token: $this->mcpToken($user))->assertOk()->json('result.tools');
        $this->assertSame(['financial_snapshot'], array_column($tools, 'name'));
        $this->assertSame(
            ['title' => 'Financial snapshot', 'readOnlyHint' => true, 'destructiveHint' => false, 'idempotentHint' => true, 'openWorldHint' => false],
            $tools[0]['annotations'],
        );
        $this->assertArrayHasKey('outputSchema', $tools[0]);

        $bare = $this->mcpToken($user, []);
        $this->assertSame([], $this->rpc('tools/list', token: $bare)->assertOk()->json('result.tools'));
        // Unlisted is uncallable: the package resolves a call against the list,
        // so a tool the scope hides answers "not found" rather than its figures.
        $this->rpc('tools/call', ['name' => 'financial_snapshot', 'arguments' => []], $bare)
            ->assertStatus(400)
            ->assertJsonPath('error.message', 'Tool [financial_snapshot] not found.');
    }

    public function test_the_snapshot_answers_with_the_glance_restated_for_its_owner_only(): void
    {
        $user = User::factory()->create();
        SavingsGoal::factory()->for($user)->create(['name' => 'Emergency fund', 'target_amount' => 5000]);
        SavingsGoal::factory()->for(User::factory())->create(['name' => 'Someone else']);

        // The phone's token first: mcpToken() ages it out of the way, while
        // apiToken() after it would mint through the assistant's client.
        [, $phone] = $this->apiToken($user, ['read:dashboard']);

        $result = $this->rpc('tools/call', ['name' => 'financial_snapshot', 'arguments' => []], $this->mcpToken($user))
            ->assertOk()
            ->json('result');

        $this->assertFalse($result['isError'] ?? false);
        $this->assertSame(['Emergency fund'], array_column($result['structuredContent']['savings_goals'], 'name'));
        $this->assertSame('5000.00', $result['structuredContent']['savings_goals'][0]['target']);

        app('auth')->forgetGuards();
        $glance = $this->withHeader('Authorization', 'Bearer '.$phone)->getJson('/api/v1/glance')->json('data');
        $this->assertSame($glance, $result['structuredContent'], 'the phone and the assistant read one field list');
    }

    /**
     * The whole way in, as a coding agent on the user's machine takes it:
     * register, sign in and consent in the browser, exchange the code with its
     * PKCE verifier, call the tool — then disconnect from the Security tab.
     */
    public function test_a_self_registered_assistant_signs_in_calls_the_tool_and_is_disconnected(): void
    {
        $redirect = 'http://localhost:53117/callback';
        $clientId = $this->postJson('/oauth/register', ['client_name' => 'Claude Code', 'redirect_uris' => [$redirect]])
            ->assertCreated()
            ->json('client_id');

        $verifier = Str::random(64);
        $challenge = rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '=');
        $user = User::factory()->create();

        $consent = $this->actingAs($user)->get('/oauth/authorize?'.http_build_query([
            'client_id' => $clientId,
            'redirect_uri' => $redirect,
            'response_type' => 'code',
            'scope' => 'read:dashboard',
            'state' => 'state-mcp',
            'code_challenge' => $challenge,
            'code_challenge_method' => 'S256',
            'resource' => url('/mcp'),
        ]))->assertOk()
            ->assertSee('Allow Claude Code?')
            ->assertSee(config('finuoso.api.scopes')['read:dashboard']);
        $this->assertStringContainsString('form-action \'self\' http://localhost:53117', $consent->headers->get('Content-Security-Policy'));

        $location = $this->post('/oauth/authorize', ['auth_token' => session('authToken')])
            ->assertRedirect()
            ->headers->get('Location');
        $this->assertStringStartsWith($redirect.'?', $location);
        parse_str((string) parse_url($location, PHP_URL_QUERY), $query);

        $token = $this->postJson('/oauth/token', [
            'grant_type' => 'authorization_code',
            'client_id' => $clientId,
            'redirect_uri' => $redirect,
            'code_verifier' => $verifier,
            'code' => $query['code'],
            'resource' => url('/mcp'),
        ])->assertOk()->json('access_token');

        $this->rpc('tools/call', ['name' => 'financial_snapshot', 'arguments' => []], $token)
            ->assertOk()
            ->assertJsonPath('result.structuredContent.savings_goals', []);

        $connections = app(ConnectedApps::class)->forUser($user);
        $this->assertCount(1, $connections);
        app(ConnectedApps::class)->revoke($user, $connections->first()->id);

        $this->rpc('tools/list', token: $token)->assertUnauthorized();
    }

    public function test_a_suspended_owner_is_refused_and_the_assistant_disconnected(): void
    {
        $user = User::factory()->create(['suspended_at' => now()]);

        $this->rpc('tools/list', token: $this->mcpToken($user))->assertUnauthorized();
        $this->assertSame(0, $user->tokens()->where('revoked', false)->count());
    }
}
