<?php

namespace Tests\Feature;

use App\Listeners\LogAuthEvent;
use Illuminate\Auth\Events\Failed;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Log;
use Tests\TestCase;

/**
 * storage/logs/auth.log is not only read by a person. App\Listeners\AlertOnAuthAnomaly
 * counts lines out of it, and fail2ban's `finuoso-auth` jail bans addresses on the
 * strength of them — so the file is an input to two automated decisions, and the one
 * field an unauthenticated caller fully controls is the submitted email.
 */
class AuthLogTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_newline_in_the_submitted_email_cannot_forge_a_log_line(): void
    {
        // Left alone, the address below writes three lines into a line-oriented
        // log: one real, two invented. That is enough to bury a real attacker's
        // address under noise, or to frame an innocent one for a ban.
        $forged = "attacker@example.test\n[2026-01-01 00:00:00] auth.WARNING: Failed login {\"email\":\"victim@example.test\"}";

        $captured = null;

        Log::shouldReceive('channel')->with('auth')->andReturnSelf();
        Log::shouldReceive('warning')->andReturnUsing(function ($message, $context) use (&$captured) {
            $captured = $context;
        });

        (new LogAuthEvent)->handle(new Failed('web', null, ['email' => $forged]));

        $this->assertStringNotContainsString("\n", $captured['email']);
        $this->assertStringNotContainsString("\r", $captured['email']);

        // The address itself is still readable — this is a scrub, not a redaction.
        $this->assertStringStartsWith('attacker@example.test', $captured['email']);
    }

    public function test_an_oversized_email_is_bounded(): void
    {
        // The other half of the same problem: the field is attacker-sized, and a
        // ten-kilobyte value makes the log unreadable without a newline in it.
        $captured = null;

        Log::shouldReceive('channel')->with('auth')->andReturnSelf();
        Log::shouldReceive('warning')->andReturnUsing(function ($message, $context) use (&$captured) {
            $captured = $context;
        });

        (new LogAuthEvent)->handle(new Failed('web', null, ['email' => str_repeat('a', 5_000)]));

        $this->assertSame(320, mb_strlen($captured['email']));
    }

    public function test_a_missing_email_stays_null_rather_than_becoming_an_empty_string(): void
    {
        // A passkey or social attempt reaches Failed with no email at all, and the
        // log line should say so rather than showing a blank address.
        $captured = null;

        Log::shouldReceive('channel')->with('auth')->andReturnSelf();
        Log::shouldReceive('warning')->andReturnUsing(function ($message, $context) use (&$captured) {
            $captured = $context;
        });

        (new LogAuthEvent)->handle(new Failed('web', null, []));

        $this->assertNull($captured['email']);
    }
}
