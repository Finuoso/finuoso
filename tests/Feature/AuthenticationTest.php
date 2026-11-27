<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AuthenticationTest extends TestCase
{
    use RefreshDatabase;

    public function test_guest_is_redirected_to_login(): void
    {
        $this->get('/dashboard')->assertRedirect('/login');
    }

    public function test_guest_json_request_gets_401(): void
    {
        $this->getJson('/dashboard')->assertUnauthorized();
    }

    public function test_login_page_renders(): void
    {
        $this->get('/login')
            ->assertOk()
            ->assertSee('Sign in');
    }

    public function test_user_can_login_with_correct_password(): void
    {
        $user = User::factory()->create();

        $this->post('/login', ['email' => $user->email, 'password' => 'password'])
            ->assertRedirect('/');
        $this->assertAuthenticatedAs($user);
    }

    public function test_login_fails_with_wrong_password(): void
    {
        $user = User::factory()->create();

        $this->from('/login')
            ->post('/login', ['email' => $user->email, 'password' => 'wrong-password'])
            ->assertRedirect('/login')
            ->assertSessionHasErrors('email');
        $this->assertGuest();
    }

    public function test_password_less_account_cannot_password_login(): void
    {
        $user = User::factory()->create(['password' => null]);

        $this->from('/login')
            ->post('/login', ['email' => $user->email, 'password' => 'password'])
            ->assertRedirect('/login')
            ->assertSessionHasErrors('email');
        $this->assertGuest();
    }

    public function test_login_is_throttled_after_five_attempts(): void
    {
        $user = User::factory()->create();

        foreach (range(1, 5) as $i) {
            $this->post('/login', ['email' => $user->email, 'password' => 'wrong-password']);
        }

        $this->post('/login', ['email' => $user->email, 'password' => 'password'])
            ->assertTooManyRequests();
        $this->assertGuest();
    }

    public function test_user_can_logout(): void
    {
        $this->signIn();

        $this->post('/logout')->assertRedirect('/');
        $this->assertGuest();
    }

    public function test_authenticated_user_is_redirected_away_from_login(): void
    {
        $this->signIn();

        $this->get('/login')->assertRedirect('/');
    }

    public function test_security_settings_page_renders(): void
    {
        $this->signIn();

        $this->get('/settings/security')
            ->assertOk()
            ->assertSee('Two-factor authentication');
    }

    public function test_cross_user_data_stays_isolated_between_sessions(): void
    {
        $userA = $this->signIn();
        $this->post('/categories', ['name' => 'Groceries', 'group_name' => 'Living', 'cash_flow' => -1, 'show_as' => 0]);

        $userB = User::factory()->create();
        $this->actingAs($userB);

        $this->get('/categories')->assertOk()->assertDontSee('Groceries');
    }
}
