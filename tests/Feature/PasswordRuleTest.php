<?php

namespace Tests\Feature;

use App\Models\Invitation;
use App\Models\User;
use App\Support\PasswordPolicy;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Password as PasswordBroker;
use Illuminate\Support\Facades\Validator;
use Illuminate\Testing\TestResponse;
use Illuminate\Validation\Rules\Password;
use Tests\TestCase;

/**
 * The password rule is stated before the first attempt, on every form that sets
 * a new password (partials/password-rule), and its number is the validator's:
 * both read PasswordPolicy::MIN_LENGTH.
 */
class PasswordRuleTest extends TestCase
{
    use RefreshDatabase;

    private const HINT = 'Passwords found in known data breaches are refused.';

    private function assertStatesTheRule(TestResponse $response, string $id): void
    {
        $min = PasswordPolicy::MIN_LENGTH;

        $response->assertOk()
            ->assertSee("At least {$min} characters. ".self::HINT)
            ->assertSee('id="'.$id.'-rule"', false)
            ->assertSee('minlength="'.$min.'" aria-describedby="'.$id.'-rule"', false);
    }

    public function test_the_invite_page_states_the_rule(): void
    {
        [, $token] = Invitation::issue('new@example.com');

        $this->assertStatesTheRule($this->get("/invite/{$token}"), 'password');
    }

    public function test_the_first_run_setup_states_the_rule(): void
    {
        $this->assertStatesTheRule($this->get('/setup'), 'password');
    }

    public function test_the_reset_password_page_states_the_rule(): void
    {
        $user = User::factory()->create();
        $token = PasswordBroker::broker()->createToken($user);

        $this->assertStatesTheRule(
            $this->get("/reset-password/{$token}?email=".urlencode($user->email)),
            'password',
        );
    }

    public function test_security_states_the_rule_when_changing_a_password(): void
    {
        $this->signIn();

        $response = $this->get('/settings/security')->assertSee('Change password');
        $this->assertStatesTheRule($response, 'new_password');
    }

    public function test_security_states_the_rule_when_setting_a_first_password(): void
    {
        $this->signIn(User::factory()->create(['password' => null]));

        $response = $this->get('/settings/security')->assertSee('Set password');
        $this->assertStatesTheRule($response, 'new_password');
    }

    public function test_the_validator_refuses_one_character_short_of_the_stated_length(): void
    {
        $rule = ['password' => [Password::default()]];

        $this->assertTrue(Validator::make(
            ['password' => str_repeat('a', PasswordPolicy::MIN_LENGTH - 1)], $rule,
        )->fails());
        $this->assertTrue(Validator::make(
            ['password' => str_repeat('a', PasswordPolicy::MIN_LENGTH)], $rule,
        )->passes());
    }
}
