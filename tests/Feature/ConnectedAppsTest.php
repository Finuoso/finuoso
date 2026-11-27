<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Settings → Security's "Connected apps and devices" card: the one place an
 * owner can take back what the client API handed out.
 */
class ConnectedAppsTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_card_lists_each_connection_with_what_it_may_do(): void
    {
        [$user] = $this->apiToken(scopes: ['read:ledger']);

        $this->actingAs($user)->get(route('settings.security'))
            ->assertOk()
            ->assertSee('Connected apps and devices')
            ->assertSee('Test client')
            ->assertSee('see your accounts, their transactions and your categories');
    }

    public function test_disconnecting_revokes_the_token(): void
    {
        [$user, $token] = $this->apiToken();
        $id = DB::table('oauth_access_tokens')->where('user_id', $user->id)->value('id');

        $this->actingAs($user)
            ->delete(route('settings.security.connected-apps.destroy', $id))
            ->assertRedirect(route('settings.security'));

        app('auth')->forgetGuards();
        $this->withHeader('Authorization', 'Bearer '.$token)->getJson('/api/v1/me')->assertUnauthorized();
    }

    public function test_another_users_connection_cannot_be_disconnected(): void
    {
        [$owner] = $this->apiToken();
        $id = DB::table('oauth_access_tokens')->where('user_id', $owner->id)->value('id');

        $this->actingAs(User::factory()->create())
            ->delete(route('settings.security.connected-apps.destroy', $id))
            ->assertNotFound();

        $this->assertFalse((bool) DB::table('oauth_access_tokens')->where('id', $id)->value('revoked'));
    }

    public function test_the_card_is_absent_with_the_api_off_and_nothing_connected(): void
    {
        config(['finuoso.api.enabled' => false]);

        $this->signIn();
        $this->get(route('settings.security'))->assertOk()->assertDontSee('Connected apps and devices');
    }
}
