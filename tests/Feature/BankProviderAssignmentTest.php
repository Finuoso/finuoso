<?php

namespace Tests\Feature;

use App\BankSync\BankConnector;
use App\BankSync\BankSyncer;
use App\BankSync\ConnectionsPanel;
use App\BankSync\Exceptions\ConnectionRefused;
use App\BankSync\ProviderRegistry;
use App\Models\Account;
use App\Models\BankConnection;
use App\Models\RemoteAccount;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\FakeBankProvider;
use Tests\TestCase;

/**
 * Two providers live at once, each user on one: the offered-and-served rule in
 * docs/bank-sync-rules.md. The instance offers `fake`; a user the operator kept
 * on `old` connects, keeps and syncs through `old` as if it were offered to
 * everyone, and none of it is draining. Only for them: everyone else's `old`
 * connections still drain.
 */
class BankProviderAssignmentTest extends TestCase
{
    use RefreshDatabase;

    private FakeBankProvider $old;

    private FakeBankProvider $new;

    private User $kept;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(CarbonImmutable::parse('2026-03-20 12:00:00'));
        config()->set('finuoso.bank_sync.enabled', true);
        config()->set('finuoso.bank_sync.provider', 'fake');
        config()->set('finuoso.bank_sync.providers', ['old' => ['enabled' => true], 'fake' => ['enabled' => true]]);

        $this->old = new class extends FakeBankProvider
        {
            public function key(): string
            {
                return 'old';
            }
        };
        $this->new = new FakeBankProvider;
        $this->app->instance($this->old::class, $this->old);
        $this->app->instance(FakeBankProvider::class, $this->new);
        $this->app->instance(ProviderRegistry::class, new ProviderRegistry($this->app, ['old' => $this->old::class, 'fake' => FakeBankProvider::class]));

        $this->kept = User::factory()->create();
        $this->kept->forceFill(['bank_sync_provider' => 'old'])->save();
    }

    private function connection(User $user, string $provider, string $account = 'ACT-1'): BankConnection
    {
        $connection = new BankConnection(['provider' => $provider]);
        $connection->credentials = ['token' => $provider];
        $connection->forceFill(['user_id' => $user->id])->save();
        RemoteAccount::query()->forceCreate([
            'user_id' => $user->id, 'bank_connection_id' => $connection->id,
            'external_id' => $account, 'name' => "{$provider} {$account}",
        ]);

        return $connection;
    }

    private function remote(BankConnection $connection): RemoteAccount
    {
        return $connection->remoteAccounts()->orderBy('id')->firstOrFail();
    }

    public function test_a_kept_user_connects_through_their_own_provider_and_not_the_instances(): void
    {
        $connector = app(BankConnector::class);

        $connection = $connector->connect($this->kept, 'old', ['setup_token' => 'tok']);
        $this->assertSame('old', $connection->provider);

        try {
            $connector->connect($this->kept, 'fake', ['setup_token' => 'tok']);
            $this->fail('A kept user was connected through the instance\'s provider.');
        } catch (ConnectionRefused) {
            $this->assertSame([], $this->new->claims);
        }
    }

    public function test_everyone_else_connects_through_the_instances_provider_only(): void
    {
        $this->expectException(ConnectionRefused::class);
        app(BankConnector::class)->connect(User::factory()->create(), 'old', ['setup_token' => 'tok']);
    }

    public function test_a_kept_users_feed_keeps_its_ledger_against_the_instances_provider(): void
    {
        $ledger = Account::factory()->for($this->kept)->create(['active' => true]);
        $connector = app(BankConnector::class);
        $connector->link($this->remote($this->connection($this->kept, 'old')), $ledger);

        $this->expectException(ConnectionRefused::class);
        $connector->link($this->remote($this->connection($this->kept, 'fake')), $ledger);
    }

    /** A kept user's connection is not draining, so one with nothing linked yet still stages history. */
    public function test_a_kept_users_connection_with_nothing_linked_still_syncs(): void
    {
        $connection = $this->connection($this->kept, 'old');
        $this->old->account('ACT-1');

        $this->assertNull(app(BankSyncer::class)->sync($connection)->skipped);
        $this->assertNotSame([], $this->old->fetches);
    }

    public function test_the_card_marks_draining_only_what_is_off_its_owners_provider(): void
    {
        $other = User::factory()->create();
        $keptOld = $this->connection($this->kept, 'old');
        $otherOld = $this->connection($other, 'old');

        $this->assertFalse(app(ConnectionsPanel::class)->for($this->kept)['draining'][$keptOld->id]);
        $this->assertSame('old', app(ConnectionsPanel::class)->for($this->kept)['offered']->key());
        $this->assertTrue(app(ConnectionsPanel::class)->for($other)['draining'][$otherOld->id]);
    }

    public function test_only_a_kept_user_is_offered_the_move(): void
    {
        $this->connection($this->kept, 'old');

        $this->signIn($this->kept);
        $this->get(route('accounts.index'))->assertOk()
            ->assertSee('data-bank-move', false)
            ->assertSee('id="bankMoveModal"', false);

        $this->signIn(User::factory()->create());
        $this->get(route('accounts.index'))->assertOk()
            ->assertDontSee('data-bank-move', false)
            ->assertDontSee('id="bankMoveModal"', false);
    }

    /** Written as the new key, not cleared, so a later --keep-live cannot pull them back. */
    public function test_moving_puts_a_kept_user_on_the_instances_provider_and_drains_their_old_connections(): void
    {
        $old = $this->connection($this->kept, 'old');
        $this->signIn($this->kept);

        $this->put(route('bank-provider.move'))
            ->assertRedirect(route('accounts.index'))
            ->assertSessionHas('status', fn (string $s) => str_contains($s, 'now go through Fake Bank'));

        $this->assertSame('fake', $this->kept->fresh()->bank_sync_provider);
        $panel = app(ConnectionsPanel::class)->for($this->kept->fresh());
        $this->assertTrue($panel['draining'][$old->id]);
        $this->assertNull($panel['moveTo']);
    }

    public function test_moving_with_nothing_to_move_to_writes_nothing(): void
    {
        $user = $this->signIn(User::factory()->create());

        $this->put(route('bank-provider.move'))
            ->assertRedirect(route('accounts.index'))
            ->assertSessionHas('status', fn (string $s) => str_contains($s, 'already go through'));

        $this->assertNull($user->fresh()->bank_sync_provider);
    }

    /** Kept on a provider since switched off, they are on the instance's already: nothing to move. */
    public function test_a_kept_user_whose_provider_is_switched_off_has_nothing_to_move_to(): void
    {
        config()->set('finuoso.bank_sync.providers.old.enabled', false);

        $this->assertNull(app(ConnectionsPanel::class)->for($this->kept)['moveTo']);
    }
}
