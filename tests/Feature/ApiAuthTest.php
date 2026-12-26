<?php

namespace Tests\Feature;

use App\Enums\AuthEventKind;
use App\Enums\ClientAudience;
use App\Enums\RevocationReason;
use App\Models\User;
use App\Services\ConnectedApps;
use App\Services\RefreshRetries;
use App\Services\UserAccountDeleter;
use App\Services\UserSuspender;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Laravel\Passport\Client;
use Laravel\Passport\ClientRepository;
use Tests\TestCase;

/**
 * The client API's way in, end to end: the browser half (sign-in, consent)
 * and the app half (PKCE code exchange, refresh), as RFC 8252 lays them out for
 * a native app. docs/api-rules.md has the reasoning these pin.
 */
class ApiAuthTest extends TestCase
{
    use RefreshDatabase;

    private const REDIRECT = 'finuoso://auth';

    private function mobileClient(): Client
    {
        return app(ClientRepository::class)->createAuthorizationCodeGrantClient(
            'Finuoso for iPhone', [self::REDIRECT], confidential: false,
        );
    }

    /** @return array{0: string, 1: string} verifier, challenge */
    private function pkce(): array
    {
        $verifier = Str::random(64);

        return [$verifier, rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '=')];
    }

    private function authorizeUrl(Client $client, string $challenge, string $scope = 'read:ledger read:dashboard'): string
    {
        return '/oauth/authorize?'.http_build_query([
            'client_id' => $client->getKey(),
            'redirect_uri' => self::REDIRECT,
            'response_type' => 'code',
            'scope' => $scope,
            'state' => 'state-123',
            'code_challenge' => $challenge,
            'code_challenge_method' => 'S256',
        ]);
    }

    /** Sign in through the browser half and come back with an authorization code. */
    private function authorize(User $user, Client $client, string $challenge): string
    {
        $this->actingAs($user)->get($this->authorizeUrl($client, $challenge))->assertOk();

        $redirect = $this->post('/oauth/authorize', ['auth_token' => session('authToken')])
            ->assertRedirect()
            ->headers->get('Location');

        $this->assertStringStartsWith(self::REDIRECT.'?', $redirect);
        parse_str((string) parse_url($redirect, PHP_URL_QUERY), $query);
        $this->assertSame('state-123', $query['state']);

        return $query['code'];
    }

    private function exchange(Client $client, string $code, string $verifier)
    {
        return $this->postJson('/oauth/token', [
            'grant_type' => 'authorization_code',
            'client_id' => $client->getKey(),
            'redirect_uri' => self::REDIRECT,
            'code_verifier' => $verifier,
            'code' => $code,
        ]);
    }

    /** A fresh guard per request, as a real one would have — the test client reuses them. */
    private function bearer(string $token)
    {
        app('auth')->forgetGuards();

        return $this->withHeader('Authorization', 'Bearer '.$token)->getJson('/api/v1/me');
    }

    public function test_the_whole_handshake_ends_in_a_token_the_api_accepts(): void
    {
        $user = User::factory()->create();
        $client = $this->mobileClient();
        [$verifier, $challenge] = $this->pkce();

        $tokens = $this->exchange($client, $this->authorize($user, $client, $challenge), $verifier)
            ->assertOk()
            ->assertJsonStructure(['access_token', 'refresh_token', 'expires_in'])
            ->json();

        $this->bearer($tokens['access_token'])
            ->assertOk()
            ->assertJsonPath('data.email', $user->email)
            ->assertJsonPath('data.scopes', ['read:ledger', 'read:dashboard']);

        // The first token of a connection is counted; ConnectedApps::isNewConnection.
        $this->assertSame(1, (int) DB::table('auth_event_counts')->where('kind', AuthEventKind::AppConnected->value)->sum('total'));
    }

    public function test_the_consent_screen_names_the_client_and_its_scopes_and_admits_the_redirect(): void
    {
        $client = $this->mobileClient();
        [, $challenge] = $this->pkce();

        $response = $this->actingAs(User::factory()->create())->get($this->authorizeUrl($client, $challenge))
            ->assertOk()
            ->assertSee('Allow Finuoso for iPhone?')
            ->assertSee(config('finuoso.api.scopes')['read:ledger'])
            ->assertSee(config('finuoso.api.scopes')['read:dashboard'])
            ->assertDontSee(config('finuoso.api.scopes')['write:transactions']);

        // Without it the browser blocks the Allow button's redirect to the app.
        $this->assertStringContainsString("form-action 'self' finuoso:", $response->headers->get('Content-Security-Policy'));
    }

    public function test_consent_is_asked_again_even_with_a_live_token_for_the_same_client(): void
    {
        $user = User::factory()->create();
        $client = $this->mobileClient();
        [$verifier, $challenge] = $this->pkce();
        $this->exchange($client, $this->authorize($user, $client, $challenge), $verifier)->assertOk();

        // Upstream would redirect straight back with a code here; a look-alike app
        // on the same custom scheme would then leave with a token unseen.
        [, $again] = $this->pkce();
        $this->actingAs($user)->get($this->authorizeUrl($client, $again))
            ->assertOk()
            ->assertSee('Allow Finuoso for iPhone?');
    }

    public function test_a_guest_is_sent_to_sign_in_and_brought_back(): void
    {
        $client = $this->mobileClient();
        [, $challenge] = $this->pkce();

        $this->get($url = $this->authorizeUrl($client, $challenge))->assertRedirect(route('login'));

        // The framework sorts the query string it files away, so compare it parsed.
        $intended = (string) session('url.intended');
        parse_str((string) parse_url($url, PHP_URL_QUERY), $asked);
        parse_str((string) parse_url($intended, PHP_URL_QUERY), $kept);
        $this->assertSame('/oauth/authorize', parse_url($intended, PHP_URL_PATH));
        $this->assertEqualsCanonicalizing($asked, $kept);
    }

    public function test_the_code_needs_the_verifier_that_made_its_challenge(): void
    {
        $client = $this->mobileClient();
        [, $challenge] = $this->pkce();
        [$otherVerifier] = $this->pkce();

        $this->exchange($client, $this->authorize(User::factory()->create(), $client, $challenge), $otherVerifier)
            ->assertStatus(400)
            ->assertJsonPath('error', 'invalid_grant');
    }

    public function test_a_code_is_spent_by_its_first_exchange(): void
    {
        $client = $this->mobileClient();
        [$verifier, $challenge] = $this->pkce();
        $code = $this->authorize(User::factory()->create(), $client, $challenge);

        $this->exchange($client, $code, $verifier)->assertOk();
        $this->exchange($client, $code, $verifier)->assertStatus(400);
    }

    public function test_a_refresh_rotates_the_pair_and_is_not_counted_as_a_new_connection(): void
    {
        $user = User::factory()->create();
        $client = $this->mobileClient();
        [$verifier, $challenge] = $this->pkce();
        $first = $this->exchange($client, $this->authorize($user, $client, $challenge), $verifier)->json();

        $second = $this->postJson('/oauth/token', [
            'grant_type' => 'refresh_token',
            'client_id' => $client->getKey(),
            'refresh_token' => $first['refresh_token'],
        ])->assertOk()->json();

        $this->bearer($second['access_token'])->assertOk();
        $this->bearer($first['access_token'])->assertUnauthorized();
        $this->assertCount(1, app(ConnectedApps::class)->forUser($user));
        $this->assertSame(1, (int) DB::table('auth_event_counts')->where('kind', AuthEventKind::AppConnected->value)->sum('total'));
    }

    /** @return array{0: Client, 1: User, 2: array<string, mixed>} a phone signed in through the browser */
    private function connectedPhone(): array
    {
        $user = User::factory()->create();
        $client = $this->mobileClient();
        [$verifier, $challenge] = $this->pkce();

        return [$client, $user, $this->exchange($client, $this->authorize($user, $client, $challenge), $verifier)->json()];
    }

    private function refresh(Client $client, string $refreshToken): TestResponse
    {
        return $this->postJson('/oauth/token', [
            'grant_type' => 'refresh_token',
            'client_id' => $client->getKey(),
            'refresh_token' => $refreshToken,
        ]);
    }

    public function test_a_refresh_whose_answer_was_lost_can_be_asked_for_again(): void
    {
        [$client, $user, $first] = $this->connectedPhone();

        // Two answers in a row that never reached the phone.
        $lost = [$this->refresh($client, $first['refresh_token'])->assertOk()->json()];
        $lost[] = $this->refresh($client, $first['refresh_token'])->assertOk()->json();
        // Overnight: the daily purge drops the used token's own row.
        $this->artisan('passport:purge')->assertSuccessful();
        $this->travel(9)->hours();
        $kept = $this->refresh($client, $first['refresh_token'])->assertOk()->json();

        // One phone, one connection: the pairs nobody received are dead.
        $this->assertCount(1, app(ConnectedApps::class)->forUser($user));
        foreach ($lost as $pair) {
            $this->bearer($pair['access_token'])->assertUnauthorized();
            $this->refresh($client, $pair['refresh_token'])->assertStatus(400);
        }
        $this->bearer($kept['access_token'])->assertOk();
        $this->assertSame(1, (int) DB::table('auth_event_counts')->where('kind', AuthEventKind::AppConnected->value)->sum('total'));
    }

    public function test_a_used_refresh_token_is_dead_once_its_replacement_is_used(): void
    {
        [$client, , $first] = $this->connectedPhone();
        $second = $this->refresh($client, $first['refresh_token'])->json();

        $this->bearer($second['access_token'])->assertOk();

        // Replayed, it is refused and costs the phone nothing.
        $this->refresh($client, $first['refresh_token'])->assertStatus(400);
        $this->bearer($second['access_token'])->assertOk();

        // Refreshing with the replacement counts as using it too.
        $third = $this->refresh($client, $second['refresh_token'])->assertOk()->json();
        $fourth = $this->refresh($client, $third['refresh_token'])->assertOk()->json();
        $this->refresh($client, $second['refresh_token'])->assertStatus(400);
        $this->bearer($fourth['access_token'])->assertOk();
        $this->refresh($client, $third['refresh_token'])->assertStatus(400);
        $this->assertSame(0, DB::table('oauth_refresh_retries')->whereNotIn('access_token_id',
            DB::table('oauth_access_tokens')->pluck('id'))->count());
    }

    public function test_a_lost_answer_does_not_outlive_a_disconnect(): void
    {
        foreach (['everywhere', 'one', 'deleted'] as $how) {
            [$client, $user, $first] = $this->connectedPhone();
            $this->refresh($client, $first['refresh_token'])->assertOk();
            $apps = app(ConnectedApps::class);

            match ($how) {
                'everywhere' => $apps->revokeAll($user),
                'one' => $apps->revoke($user, $apps->forUser($user)->sole()->id),
                'deleted' => $apps->purge($user),
            };

            $this->refresh($client, $first['refresh_token'])->assertStatus(400);
        }

        // The row that named the pair goes with the daily purge.
        app(RefreshRetries::class)->prune();
        $this->assertSame(0, DB::table('oauth_refresh_retries')->count());
    }

    public function test_an_assistants_spent_refresh_token_is_refused_and_costs_it_nothing(): void
    {
        config(['finuoso.mcp.enabled' => true]);
        $user = User::factory()->create();
        $assistant = $this->mobileClient();
        $assistant->forceFill(['audience' => ClientAudience::Mcp->value])->save();
        [$verifier, $challenge] = $this->pkce();
        $first = $this->exchange($assistant, $this->authorize($user, $assistant, $challenge), $verifier)->assertOk()->json();

        $second = $this->refresh($assistant, $first['refresh_token'])->assertOk()->json();

        // The same token again before the new pair is used, as two of a hosted
        // assistant's processes may send it: refused, and the pair stays good.
        $this->refresh($assistant, $first['refresh_token'])->assertStatus(400)->assertJsonPath('error', 'invalid_grant');

        app('auth')->forgetGuards();
        $this->withHeader('Authorization', 'Bearer '.$second['access_token'])
            ->postJson('/mcp', ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list'])->assertOk();
        $this->refresh($assistant, $second['refresh_token'])->assertOk();
        $this->assertSame(0, DB::table('oauth_refresh_retries')->count());
    }

    public function test_only_the_client_that_held_the_token_can_ask_again(): void
    {
        [$client, , $first] = $this->connectedPhone();
        $this->refresh($client, $first['refresh_token'])->assertOk();

        $this->refresh($this->mobileClient(), $first['refresh_token'])->assertStatus(400);
        $this->refresh($client, $first['refresh_token'])->assertOk();
    }

    public function test_a_suspended_account_cannot_authorize(): void
    {
        $user = User::factory()->create(['suspended_at' => now()]);
        $client = $this->mobileClient();
        [, $challenge] = $this->pkce();

        $this->actingAs($user)->get($this->authorizeUrl($client, $challenge))->assertRedirect(route('login'));
    }

    public function test_suspension_is_refused_at_the_api_and_revokes_every_token(): void
    {
        [$user, $token] = $this->apiToken();
        $this->bearer($token)->assertOk();

        $user->forceFill(['suspended_at' => now()])->save();

        $this->bearer($token)->assertUnauthorized();
        $this->assertSame(0, DB::table('oauth_access_tokens')->where('user_id', $user->id)->where('revoked', false)->count());
    }

    public function test_signing_out_everywhere_revokes_the_refresh_token_too(): void
    {
        $user = User::factory()->create();
        $client = $this->mobileClient();
        [$verifier, $challenge] = $this->pkce();
        $tokens = $this->exchange($client, $this->authorize($user, $client, $challenge), $verifier)->json();

        app(UserSuspender::class)->revokeSessions($user, RevocationReason::Operator);

        $this->bearer($tokens['access_token'])->assertUnauthorized();
        $this->postJson('/oauth/token', [
            'grant_type' => 'refresh_token',
            'client_id' => $client->getKey(),
            'refresh_token' => $tokens['refresh_token'],
        ])->assertStatus(400);
    }

    public function test_an_app_can_disconnect_itself_and_nothing_else(): void
    {
        $user = User::factory()->create();
        $client = $this->mobileClient();
        $connect = function () use ($user, $client) {
            [$verifier, $challenge] = $this->pkce();

            return $this->exchange($client, $this->authorize($user, $client, $challenge), $verifier)->json();
        };
        $phone = $connect();
        $tablet = $connect();
        [$other, $otherToken] = $this->apiToken();

        app('auth')->forgetGuards();
        $this->withHeader('Authorization', 'Bearer '.$phone['access_token'])->deleteJson('/api/v1/connection')
            ->assertOk()->assertExactJson(['data' => ['disconnected' => true]]);

        // Its access token and its refresh token are both gone, so it cannot come back.
        $this->bearer($phone['access_token'])->assertUnauthorized();
        $this->postJson('/oauth/token', [
            'grant_type' => 'refresh_token',
            'client_id' => $client->getKey(),
            'refresh_token' => $phone['refresh_token'],
        ])->assertStatus(400);

        // The same account's other device, on the same client, stays; so does everyone else.
        $this->bearer($tablet['access_token'])->assertOk();
        $this->assertCount(1, app(ConnectedApps::class)->forUser($user));
        $this->bearer($otherToken)->assertOk()->assertJsonPath('data.email', $other->email);
    }

    public function test_disconnecting_needs_a_token_of_its_own_and_no_scope(): void
    {
        $this->deleteJson('/api/v1/connection')->assertUnauthorized();

        [$user, $token] = $this->apiToken(scopes: []);
        $assistant = $this->mcpToken($user);

        // An assistant's connection belongs to the other door, and is ended on the web.
        $this->withHeader('Authorization', 'Bearer '.$assistant)->deleteJson('/api/v1/connection')
            ->assertUnauthorized()->assertJsonPath('code', 'invalid_token');

        app('auth')->forgetGuards();
        $this->withHeader('Authorization', 'Bearer '.$token)->deleteJson('/api/v1/connection')->assertOk();
        $this->bearer($token)->assertUnauthorized();
    }

    public function test_deleting_the_account_removes_its_oauth_rows(): void
    {
        $user = User::factory()->create();
        $client = $this->mobileClient();
        [$verifier, $challenge] = $this->pkce();
        $this->exchange($client, $this->authorize($user, $client, $challenge), $verifier)->assertOk();

        app(UserAccountDeleter::class)->delete($user);

        $this->assertSame(0, DB::table('oauth_access_tokens')->count());
        $this->assertSame(0, DB::table('oauth_refresh_tokens')->count());
        $this->assertSame(0, DB::table('oauth_auth_codes')->count());
    }

    public function test_a_redirect_that_could_run_content_is_refused_when_the_client_is_registered(): void
    {
        $this->artisan('finuoso:api-client', ['name' => 'Bad', '--redirect' => ['javascript:alert(1)']])
            ->assertFailed();
        $this->artisan('finuoso:api-client', ['name' => 'Finuoso for iPhone', '--redirect' => [self::REDIRECT]])
            ->expectsOutputToContain('Client id:')
            ->assertSuccessful();

        $this->assertNull(Client::query()->where('name', 'Finuoso for iPhone')->value('secret'));
    }
}
