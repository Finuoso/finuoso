<?php

namespace Tests\Feature;

use App\Events\AccountClosing;
use App\Models\User;
use App\Services\UserAccountDeleter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Exceptions;
use RuntimeException;
use Tests\TestCase;

/**
 * AccountClosing, the one event core fires for a package's sake: a billing
 * package cancels the subscription before the account row goes. See
 * docs/access-rules.md, "Closing an account".
 */
class AccountClosingTest extends TestCase
{
    use RefreshDatabase;

    public function test_it_fires_before_the_delete_while_the_account_is_still_there(): void
    {
        $user = User::factory()->create();
        $seen = null;

        Event::listen(AccountClosing::class, function (AccountClosing $event) use (&$seen) {
            // Still present: the listener has to read what it needs off the
            // row (a customer id, say) before the delete takes it.
            $seen = User::query()->whereKey($event->user->id)->exists();
        });

        app(UserAccountDeleter::class)->delete($user);

        $this->assertTrue($seen);
        $this->assertDatabaseMissing('users', ['id' => $user->id]);
    }

    public function test_a_listener_that_throws_is_reported_and_cannot_stop_the_delete(): void
    {
        // The owner asked to leave. A payment provider that is down is a
        // problem for the package to retry, never a reason to keep their data.
        Exceptions::fake();
        $user = User::factory()->create();

        Event::listen(AccountClosing::class, fn () => throw new RuntimeException('provider down'));

        app(UserAccountDeleter::class)->delete($user);

        $this->assertDatabaseMissing('users', ['id' => $user->id]);
        Exceptions::assertReported(RuntimeException::class);
    }
}
