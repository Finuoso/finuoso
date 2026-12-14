<?php

namespace Tests\Feature;

use App\Enums\ClientAudience;
use App\Models\Account;
use App\Models\Budget;
use App\Models\Category;
use App\Models\SavingsGoal;
use App\Models\TrackingEntry;
use App\Models\Transaction;
use App\Models\TransactionSplit;
use App\Models\User;
use App\Services\ConnectedApps;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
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
            ->assertJsonPath('scopes_supported', config('finuoso.mcp.scopes'));

        $this->getJson('/.well-known/oauth-authorization-server')
            ->assertOk()
            ->assertJsonPath('authorization_endpoint', route('passport.authorizations.authorize'))
            ->assertJsonPath('token_endpoint', route('passport.token'))
            ->assertJsonPath('registration_endpoint', route('mcp.register'))
            ->assertJsonPath('code_challenge_methods_supported', ['S256'])
            ->assertJsonPath('scopes_supported', config('finuoso.mcp.scopes'));
    }

    public function test_no_token_is_401_pointing_at_our_metadata(): void
    {
        $this->rpc('tools/list')
            ->assertUnauthorized()
            ->assertHeader('WWW-Authenticate', 'Bearer realm="mcp", resource_metadata="'.url('/.well-known/oauth-protected-resource/mcp').'"');
    }

    public function test_a_client_that_accepts_anything_still_gets_the_401_not_the_sign_in_page(): void
    {
        $this->withHeaders(['Accept' => '*/*'])
            ->post('/mcp', ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list'])
            ->assertUnauthorized()
            ->assertHeader('WWW-Authenticate', 'Bearer realm="mcp", resource_metadata="'.url('/.well-known/oauth-protected-resource/mcp').'"');
    }

    public function test_the_prune_removes_only_assistant_clients_that_hold_no_connection(): void
    {
        $user = User::factory()->create();
        $client = fn (string $name, string $audience = 'mcp', int $minutesOld = 120) => $this->insertClient($name, $audience, $minutesOld);
        $token = function (string $clientId, bool $revoked = false, int $expiresInMinutes = 60, ?int $refreshDays = null) use ($user) {
            $id = Str::random(80);
            DB::table('oauth_access_tokens')->insert([
                'id' => $id, 'user_id' => $user->id, 'client_id' => $clientId, 'name' => null,
                'scopes' => '["read:dashboard"]', 'revoked' => $revoked,
                'created_at' => now(), 'updated_at' => now(), 'expires_at' => now()->addMinutes($expiresInMinutes),
            ]);
            if ($refreshDays !== null) {
                DB::table('oauth_refresh_tokens')->insert([
                    'id' => Str::random(80), 'access_token_id' => $id, 'revoked' => false,
                    'expires_at' => now()->addDays($refreshDays),
                ]);
            }
        };

        $abandoned = $client('abandoned');
        $disconnected = $client('disconnected');
        $token($disconnected, revoked: true, refreshDays: 30);
        $connected = $client('connected');
        $token($connected);
        // Its access token ran out a week ago, and it can still refresh: the
        // card still lists it, so the prune must not take it.
        $idle = $client('idle');
        $token($idle, expiresInMinutes: -60 * 24 * 7, refreshDays: 20);
        $signingIn = $client('signing in');
        DB::table('oauth_auth_codes')->insert([
            'id' => Str::random(80), 'user_id' => $user->id, 'client_id' => $signingIn,
            'scopes' => '["read:dashboard"]', 'revoked' => false, 'expires_at' => now()->addMinutes(10),
        ]);
        // Still inside the hour's grace: a sign-in may yet reach consent.
        $fresh = $client('fresh', minutesOld: 20);
        $phone = $client('phone', audience: 'api');

        $this->artisan('finuoso:prune-assistant-clients')
            ->expectsOutput('Removed 2 unused assistant clients.')
            ->assertSuccessful();

        $this->assertEqualsCanonicalizing(
            [$connected, $idle, $signingIn, $fresh, $phone],
            DB::table('oauth_clients')->pluck('id')->all(),
        );
        $this->assertSame(0, DB::table('oauth_access_tokens')->where('client_id', $disconnected)->count());
        $this->assertSame(1, DB::table('oauth_refresh_tokens')->count(), 'only the idle connection\'s refresh row is left');
        $this->assertCount(2, app(ConnectedApps::class)->forUser($user));
    }

    private function insertClient(string $name, string $audience = 'mcp', int $minutesOld = 120): string
    {
        $id = (string) Str::uuid();
        DB::table('oauth_clients')->insert([
            'id' => $id, 'name' => $name, 'secret' => null, 'provider' => null,
            'redirect_uris' => '["http://localhost:1/callback"]',
            'grant_types' => '["authorization_code","refresh_token"]',
            'revoked' => false, 'audience' => $audience,
            'created_at' => now()->subMinutes($minutesOld), 'updated_at' => now()->subMinutes($minutesOld),
        ]);

        return $id;
    }

    private function register(string $ip = '160.79.104.10'): TestResponse
    {
        return $this->withServerVariables(['REMOTE_ADDR' => $ip])
            ->postJson('/oauth/register', ['redirect_uris' => ['https://claude.ai/api/mcp/auth_callback']]);
    }

    public function test_registration_is_refused_while_the_unclaimed_ceiling_is_full(): void
    {
        config(['finuoso.mcp.unclaimed_clients' => 3]);
        Log::shouldReceive('channel')->with('auth')->once()->andReturnSelf();
        Log::shouldReceive('warning')->once()
            ->with('Assistant registration refused: unclaimed client ceiling reached', ['ceiling' => 3]);

        // A phone's client and a finished assistant sign-in hold a place in
        // nothing: only rows a stranger's registrations could be are counted.
        $this->insertClient('phone', audience: 'api');
        $connected = $this->insertClient('connected');
        DB::table('oauth_access_tokens')->insert([
            'id' => Str::random(80), 'user_id' => User::factory()->create()->id, 'client_id' => $connected,
            'name' => null, 'scopes' => '["read:dashboard"]', 'revoked' => false,
            'created_at' => now(), 'updated_at' => now(), 'expires_at' => now()->addHour(),
        ]);

        $this->register()->assertCreated();
        $this->register()->assertCreated();
        $this->register()->assertCreated();

        // From any address: the ceiling is the table's, not the caller's. A
        // second refusal inside the hour writes no second log line.
        $this->register('198.51.100.7')
            ->assertStatus(503)
            ->assertHeader('Retry-After', '3600')
            ->assertJsonPath('error', 'temporarily_unavailable');
        $this->register()->assertStatus(503);
        $this->assertSame(5, DB::table('oauth_clients')->count());
    }

    public function test_the_prune_reopens_a_full_ceiling(): void
    {
        config(['finuoso.mcp.unclaimed_clients' => 2]);
        $this->insertClient('abandoned', minutesOld: 90);
        $this->insertClient('abandoned too', minutesOld: 90);

        $this->register()->assertStatus(503);
        $this->artisan('finuoso:prune-assistant-clients')->assertSuccessful();
        $this->register()->assertCreated();
    }

    public function test_one_vendor_address_registers_for_many_users_within_its_hour(): void
    {
        // The regression: at the old default of 10 an hour per address, the
        // eleventh person connecting through one hosted assistant was refused.
        foreach (range(1, 25) as $n) {
            $this->register()->assertCreated();
        }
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
        // A budget with a gap, so the identity below covers both budget readings.
        $groceries = Category::factory()->for($user)->create(['name' => 'Groceries']);
        Budget::factory()->for($user)->for($groceries)->create(['year' => (int) now()->year, 'amount' => 1200]);
        TrackingEntry::factory()->for($user)->for($groceries)->create(['year' => (int) now()->year, 'month' => 1, 'amount' => 400]);

        [, $phone] = $this->apiToken($user, ['read:dashboard']);

        $result = $this->rpc('tools/call', ['name' => 'financial_snapshot', 'arguments' => []], $this->mcpToken($user))
            ->assertOk()
            ->json('result');

        $this->assertFalse($result['isError'] ?? false);
        $this->assertSame(['Emergency fund'], array_column($result['structuredContent']['savings_goals'], 'name'));
        $this->assertSame('5000.00', $result['structuredContent']['savings_goals'][0]['target']);
        $this->assertSame(1, $result['structuredContent']['budget']['months_tracked']);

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

    /** @return array<string, mixed> the tool's result, asserted not to be an error */
    private function findTransactions(string $token, array $arguments = []): array
    {
        $result = $this->rpc('tools/call', ['name' => 'find_transactions', 'arguments' => $arguments], $token)
            ->assertOk()->json('result');
        $this->assertFalse($result['isError'] ?? false, $result['content'][0]['text'] ?? '');

        return $result['structuredContent'];
    }

    public function test_the_lookup_is_listed_read_only_under_read_ledger_and_hidden_while_accounts_are_off(): void
    {
        $user = User::factory()->create();

        $tools = $this->rpc('tools/list', token: $this->mcpToken($user, ['read:dashboard', 'read:ledger']))
            ->assertOk()->json('result.tools');
        $this->assertSame(['financial_snapshot', 'find_transactions'], array_column($tools, 'name'));
        $this->assertSame(
            ['title' => 'Find transactions', 'readOnlyHint' => true, 'destructiveHint' => false, 'idempotentHint' => true, 'openWorldHint' => false],
            $tools[1]['annotations'],
        );

        $dashboardOnly = $this->mcpToken($user, ['read:dashboard']);
        $this->assertSame(['financial_snapshot'], array_column($this->rpc('tools/list', token: $dashboardOnly)->json('result.tools'), 'name'));
        $this->rpc('tools/call', ['name' => 'find_transactions', 'arguments' => []], $dashboardOnly)->assertStatus(400);

        // Accounts off: to this user the ledger does not exist, scope or no scope.
        $user->settings->fill(['accounts_enabled' => false])->save();
        $ledger = $this->mcpToken($user, ['read:ledger']);
        $this->assertSame([], $this->rpc('tools/list', token: $ledger)->json('result.tools'));
        $this->rpc('tools/call', ['name' => 'find_transactions', 'arguments' => []], $ledger)->assertStatus(400);
    }

    public function test_the_lookup_filters_like_the_ledger_and_reports_the_total_beside_a_capped_page(): void
    {
        $user = User::factory()->create();
        $checking = Account::factory()->for($user)->create(['name' => 'Checking']);
        $card = Account::factory()->for($user)->create(['name' => 'Rewards Card']);
        $groceries = Category::factory()->for($user)->create(['name' => 'Groceries']);
        $household = Category::factory()->for($user)->create(['name' => 'Household']);

        $row = fn (Account $account, string $date, float $amount, string $payee, array $extra = []) => Transaction::factory()
            ->for($user)->for($account)->create(['date' => $date, 'amount' => $amount, 'payee' => $payee] + $extra);

        $row($checking, '2026-03-04', -84.00, 'COSTCO WHSE #123', ['category_id' => $groceries->id]);
        $row($checking, '2026-03-20', -212.50, 'Costco Gas', ['memo' => 'fill-up']);
        $row($card, '2026-04-02', -84.10, 'Hardware Store', ['category_id' => $household->id]);
        $row($checking, '2026-03-15', 2500.00, 'Payroll');
        $split = $row($card, '2026-03-28', -60.00, 'Target');
        TransactionSplit::factory()->for($split)->create(['category_id' => $groceries->id, 'amount' => -40]);
        TransactionSplit::factory()->for($split)->create(['category_id' => $household->id, 'amount' => -20]);
        // Another user's Costco run, which nothing here may see.
        Transaction::factory()->create(['payee' => 'Costco', 'date' => '2026-03-05']);

        $token = $this->mcpToken($user, ['read:ledger']);

        $costco = $this->findTransactions($token, ['text' => 'costco', 'from' => '2026-03-01', 'to' => '2026-03-31']);
        $this->assertSame(['Costco Gas', 'COSTCO WHSE #123'], array_column($costco['transactions'], 'payee'), 'newest first');
        $this->assertSame([
            'id' => Transaction::where('payee', 'COSTCO WHSE #123')->value('id'),
            'date' => '2026-03-04', 'account' => 'Checking', 'amount' => '-84.00',
            'payee' => 'COSTCO WHSE #123', 'memo' => null, 'category' => 'Groceries', 'splits' => [],
            'status' => 'uncleared', 'transfer' => false,
        ], $costco['transactions'][1]);

        // "What was that $84 charge": magnitude, so a charge is found by its price.
        $eightyFour = $this->findTransactions($token, ['amount_min' => 83.5, 'amount_max' => 84.5]);
        $this->assertSame(['Hardware Store', 'COSTCO WHSE #123'], array_column($eightyFour['transactions'], 'payee'));

        $this->assertSame(['Payroll'], array_column($this->findTransactions($token, ['direction' => 'in'])['transactions'], 'payee'));
        $this->assertSame(['Hardware Store', 'Target'], array_column($this->findTransactions($token, ['account' => 'rewards card'])['transactions'], 'payee'));

        // A split is found by the category of one of its lines, as on the ledger page.
        $byCategory = $this->findTransactions($token, ['category' => 'GROCERIES']);
        $this->assertSame(['Target', 'COSTCO WHSE #123'], array_column($byCategory['transactions'], 'payee'));
        $this->assertNull($byCategory['transactions'][0]['category']);
        $this->assertSame([['category' => 'Groceries', 'amount' => '-40.00'], ['category' => 'Household', 'amount' => '-20.00']], $byCategory['transactions'][0]['splits']);

        // The cap: two of five listed, and the total says it was a slice.
        $page = $this->findTransactions($token, ['limit' => 2]);
        $this->assertSame([5, 2], [$page['matching'], $page['returned']]);
        $this->assertSame(['Hardware Store', 'Target'], array_column($page['transactions'], 'payee'));
    }

    public function test_the_lookup_names_what_would_match_and_refuses_an_unbounded_page(): void
    {
        $user = User::factory()->create();
        Account::factory()->for($user)->create(['name' => 'Checking']);
        Category::factory()->for($user)->create(['name' => 'Dining Out']);
        $token = $this->mcpToken($user, ['read:ledger']);

        $call = fn (array $arguments) => $this->rpc('tools/call', ['name' => 'find_transactions', 'arguments' => $arguments], $token)
            ->assertOk()->json('result');

        $unknown = $call(['account' => 'Savings']);
        $this->assertTrue($unknown['isError']);
        $this->assertSame('No account is named "Savings". The user\'s accounts are: Checking.', $unknown['content'][0]['text']);

        $this->assertStringContainsString('Dining Out', $call(['category' => 'Restaurants'])['content'][0]['text']);
        $this->assertTrue($call(['limit' => 500])['isError']);
        $this->assertTrue($call(['from' => '2026-04-01', 'to' => '2026-03-01'])['isError']);
    }
}
