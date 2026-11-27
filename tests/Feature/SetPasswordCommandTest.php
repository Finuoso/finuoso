<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Tests\TestCase;

/**
 * finuoso:set-password bypasses every web path that writes an auth.log line,
 * so it writes its own: a console password change is otherwise invisible.
 */
class SetPasswordCommandTest extends TestCase
{
    use RefreshDatabase;

    public function test_it_sets_the_password_and_leaves_an_audit_line(): void
    {
        $user = User::factory()->create(['email' => 'a@example.com']);
        $user->forceFill(['is_admin' => true])->save();

        $captured = null;
        Log::shouldReceive('channel')->with('auth')->andReturnSelf();
        Log::shouldReceive('notice')->once()->andReturnUsing(function ($message, $context) use (&$captured) {
            $captured = [$message, $context];
        });

        $this->artisan('finuoso:set-password', ['email' => 'a@example.com'])
            ->expectsQuestion('New password (min 8 characters)', 'correct-horse')
            ->expectsQuestion('Confirm password', 'correct-horse')
            ->assertSuccessful();

        $this->assertTrue(Hash::check('correct-horse', $user->fresh()->password));
        $this->assertSame('Password set from console', $captured[0]);
        $this->assertSame(['user_id' => $user->id, 'email' => 'a@example.com', 'is_admin' => true], $captured[1]);
    }

    public function test_a_refused_change_leaves_no_line(): void
    {
        User::factory()->create(['email' => 'a@example.com']);
        Log::shouldReceive('channel')->never();

        $this->artisan('finuoso:set-password', ['email' => 'a@example.com'])
            ->expectsQuestion('New password (min 8 characters)', 'short')
            ->expectsQuestion('Confirm password', 'short')
            ->assertFailed();
    }
}
