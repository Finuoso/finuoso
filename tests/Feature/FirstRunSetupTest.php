<?php

namespace Tests\Feature;

use App\Models\User;
use App\Support\FirstRunSetup;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * The first-run setup rule (App\Support\FirstRunSetup): /setup creates a fresh
 * install's administrator, only for whoever holds the code the release container
 * printed, and closes for good once an administrator exists.
 */
class FirstRunSetupTest extends TestCase
{
    use RefreshDatabase;

    private function claim(array $overrides = []): TestResponse
    {
        return $this->from('/setup')->post('/setup', $overrides + [
            'setup_code' => FirstRunSetup::code(),
            'name' => 'Pat Owner',
            'email' => 'pat@example.com',
            'password' => 'correct-horse-battery',
            'password_confirmation' => 'correct-horse-battery',
        ]);
    }

    public function test_a_fresh_install_offers_setup(): void
    {
        $this->get('/setup')->assertOk()->assertSee('Set up Finuoso');
        $this->get('/login')->assertOk()->assertSee('no administrator yet');
    }

    public function test_the_right_code_creates_a_signed_in_administrator(): void
    {
        // Straight to the first-run setup, once: the owner starts with nothing.
        $this->claim()->assertRedirect(route('budget.setup.start'));

        $user = User::query()->where('email', 'pat@example.com')->sole();
        $this->assertTrue((bool) $user->is_admin);
        $this->assertSame('Pat Owner', $user->name);
        $this->assertAuthenticatedAs($user);
    }

    public function test_an_address_typed_in_capitals_can_still_sign_in_with_a_password(): void
    {
        // The lockout this pins: Fortify lowercases the address typed at /login,
        // and SQLite compares case-sensitively, so an administrator stored as
        // typed could never sign in with a password once this session ended.
        $this->claim(['email' => 'Pat@Example.com']);
        $this->assertSame('pat@example.com', User::query()->sole()->email);

        auth()->logout();
        $this->post('/login', ['email' => 'PAT@example.com', 'password' => 'correct-horse-battery']);

        $this->assertAuthenticatedAs(User::query()->sole());
    }

    public function test_a_capitalized_copy_of_an_existing_address_is_refused_as_taken(): void
    {
        User::factory()->create(['email' => 'pat@example.com']);

        $this->claim(['email' => 'Pat@Example.com'])
            ->assertRedirect('/setup')
            ->assertSessionHasErrors('email');

        $this->assertSame(1, User::query()->count());
    }

    public function test_a_wrong_code_creates_nothing(): void
    {
        $this->claim(['setup_code' => 'AAAA-AAAA-AAAA'])
            ->assertRedirect('/setup')
            ->assertSessionHasErrors('setup_code');

        $this->assertSame(0, User::query()->count());
        $this->assertGuest();
    }

    public function test_the_code_is_forgiving_about_how_it_was_typed(): void
    {
        $code = FirstRunSetup::code();

        $this->assertTrue(FirstRunSetup::matches(strtolower(str_replace('-', ' ', $code))));
        $this->assertFalse(FirstRunSetup::matches(''));
        $this->assertMatchesRegularExpression('/^[0-9A-HJKMNP-TV-Z]{4}(-[0-9A-HJKMNP-TV-Z]{4}){2}$/', $code);
    }

    public function test_the_code_follows_the_app_key(): void
    {
        $before = FirstRunSetup::code();
        config(['app.key' => 'base64:'.base64_encode(random_bytes(32))]);

        $this->assertNotSame($before, FirstRunSetup::code());
    }

    public function test_setup_closes_once_an_administrator_exists(): void
    {
        $this->claim();
        auth()->logout();

        $this->get('/setup')->assertNotFound();
        $this->claim(['email' => 'second@example.com'])->assertNotFound();
        $this->get('/login')->assertDontSee('no administrator yet');
        $this->assertSame(1, User::query()->where('is_admin', true)->count());
    }

    public function test_a_non_administrator_does_not_close_it(): void
    {
        User::factory()->create(['email' => 'pat@example.com']);

        $this->get('/setup')->assertOk();
        // and the owner cannot take an address already in use
        $this->claim()->assertSessionHasErrors('email');
    }

    public function test_only_a_suspended_administrator_leaves_it_open(): void
    {
        User::factory()->create()->forceFill(['is_admin' => true, 'suspended_at' => now()])->save();

        $this->get('/setup')->assertOk();
    }

    public function test_the_command_prints_the_code_only_while_open(): void
    {
        $this->artisan('finuoso:setup-code')
            ->expectsOutputToContain(FirstRunSetup::code())
            ->expectsOutputToContain(route('setup.show'))
            ->assertSuccessful();

        User::factory()->create()->forceFill(['is_admin' => true])->save();

        $this->artisan('finuoso:setup-code')
            ->doesntExpectOutputToContain(FirstRunSetup::code())
            ->expectsOutputToContain('Setup is complete')
            ->assertSuccessful();
    }

    public function test_a_signed_in_visitor_is_sent_home(): void
    {
        $this->signIn();

        $this->get('/setup')->assertRedirect();
    }
}
