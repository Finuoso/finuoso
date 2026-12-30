<?php

namespace Tests\Feature;

use App\Enums\ClientAudience;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Passport\Client;
use Laravel\Passport\ClientRepository;
use Tests\TestCase;

/**
 * What an app meets before anyone is signed in: GET /api/v1/server, and the
 * login page it opens. The server-lookup and app sign-in rules in docs/api-rules.md.
 */
class ApiServerTest extends TestCase
{
    use RefreshDatabase;

    private function client(ClientAudience $audience = ClientAudience::Api): Client
    {
        $client = app(ClientRepository::class)->createAuthorizationCodeGrantClient('Finuoso', ['finuoso://auth'], confidential: false);
        $client->forceFill(['audience' => $audience->value])->save();

        return $client;
    }

    public function test_it_answers_without_a_token_with_the_client_id_and_every_scope(): void
    {
        $client = $this->client();
        config(['finuoso.api.app_client_id' => $client->getKey(), 'finuoso.api.min_app_version' => '1.2.0']);

        $this->getJson('/api/v1/server')->assertOk()->assertExactJson(['data' => [
            'client_id' => $client->getKey(),
            'scopes' => array_keys(config('finuoso.api.scopes')),
            'api' => ['version' => '1', 'min_app_version' => '1.2.0'],
        ]]);
        // A dead token is no reason to refuse it: the app is about to replace it.
        $this->withHeader('Authorization', 'Bearer nonsense')->getJson('/api/v1/server')->assertOk();
    }

    public function test_the_client_id_is_null_unless_it_names_a_live_app_client(): void
    {
        $clientId = fn () => $this->getJson('/api/v1/server')->assertOk()->json('data.client_id');
        $this->assertNull($clientId());

        config(['finuoso.api.app_client_id' => 'not-a-client']);
        $this->assertNull($clientId());

        config(['finuoso.api.app_client_id' => $this->client(ClientAudience::Mcp)->getKey()]);
        $this->assertNull($clientId());

        $revoked = $this->client();
        $revoked->forceFill(['revoked' => true])->save();
        config(['finuoso.api.app_client_id' => $revoked->getKey()]);
        $this->assertNull($clientId());
    }

    public function test_it_is_404_while_the_api_is_off_and_limited_by_address(): void
    {
        config(['finuoso.api.requests_per_minute' => 1]);
        $this->getJson('/api/v1/server')->assertOk();
        $this->getJson('/api/v1/server')->assertTooManyRequests()->assertJsonPath('code', 'rate_limited');

        config(['finuoso.api.enabled' => false]);
        $this->getJson('/api/v1/server')->assertNotFound();
    }

    public function test_google_is_left_off_only_for_a_sign_in_an_app_started_and_only_when_asked(): void
    {
        config(['services.google.client_id' => 'google-client']);
        $from = fn (?Client $client) => $this->flushSession()->withSession($client === null ? [] : [
            'url.intended' => url('/oauth/authorize').'?'.http_build_query(['client_id' => $client->getKey(), 'response_type' => 'code']),
        ])->get('/login')->assertOk();
        $app = $this->client();

        $from($app)->assertSee('Sign in with Google');

        config(['finuoso.api.hide_social_sign_in' => true]);
        $from($app)->assertDontSee('Sign in with Google')->assertSee('Sign in with a passkey');
        $from(null)->assertSee('Sign in with Google');
        $from($this->client(ClientAudience::Mcp))->assertSee('Sign in with Google');
        $this->flushSession()->withSession(['url.intended' => url('/budget')])->get('/login')->assertSee('Sign in with Google');
    }

    /** Through the real redirect, so the setting reads what the guest middleware stores and not what a test does. */
    public function test_the_setting_reads_the_redirect_the_authorize_route_makes(): void
    {
        config(['services.google.client_id' => 'google-client', 'finuoso.api.hide_social_sign_in' => true]);

        $this->get('/oauth/authorize?'.http_build_query(['client_id' => $this->client()->getKey(),
            'redirect_uri' => 'finuoso://auth', 'response_type' => 'code', 'scope' => 'read:ledger', 'state' => 's',
            'code_challenge' => str_repeat('a', 43), 'code_challenge_method' => 'S256']))->assertRedirect('/login');
        $this->get('/login')->assertOk()->assertDontSee('Sign in with Google');
    }
}
