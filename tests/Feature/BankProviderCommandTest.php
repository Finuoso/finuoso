<?php

namespace Tests\Feature;

use App\BankSync\ProviderRegistry;
use App\Enums\BankConnectionStatus;
use App\Models\BankConnection;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\FakeBankProvider;
use Tests\TestCase;

/**
 * finuoso:bank-provider over App\BankSync\ProviderAssignment: keeping a
 * retiring provider's live users on it before the instance changes provider,
 * and putting one user on a provider by hand. The offered-and-served rule in
 * docs/bank-sync-rules.md.
 */
class BankProviderCommandTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config()->set('finuoso.bank_sync.enabled', true);
        config()->set('finuoso.bank_sync.provider', 'old');
        config()->set('finuoso.bank_sync.providers', ['old' => ['enabled' => true], 'fake' => ['enabled' => true]]);
        $old = new class extends FakeBankProvider
        {
            public function key(): string
            {
                return 'old';
            }

            public function label(): string
            {
                return 'Old Bridge';
            }
        };
        $this->app->instance($old::class, $old);
        $this->app->instance(ProviderRegistry::class, new ProviderRegistry($this->app, ['old' => $old::class, 'fake' => FakeBankProvider::class]));
    }

    private function userWith(string $provider, BankConnectionStatus $status): User
    {
        $user = User::factory()->create();
        $connection = new BankConnection(['provider' => $provider]);
        $connection->credentials = [];
        $connection->forceFill(['user_id' => $user->id, 'status' => $status])->save();

        return $user;
    }

    public function test_keep_live_keeps_exactly_the_users_still_on_the_provider(): void
    {
        $active = $this->userWith('old', BankConnectionStatus::Active);
        $needsAttention = $this->userWith('old', BankConnectionStatus::NeedsAttention);
        $disconnected = $this->userWith('old', BankConnectionStatus::Disconnected);
        $elsewhere = $this->userWith('fake', BankConnectionStatus::Active);
        $never = User::factory()->create();

        $this->artisan('finuoso:bank-provider old --keep-live')
            ->expectsOutput('Kept 2 users on Old Bridge.')
            ->assertSuccessful();

        $this->assertSame('old', $active->fresh()->bank_sync_provider);
        $this->assertSame('old', $needsAttention->fresh()->bank_sync_provider);
        // Grandfathering is for users of the old provider, not for old accounts:
        // these get whatever the instance offers next.
        $this->assertNull($disconnected->fresh()->bank_sync_provider);
        $this->assertNull($elsewhere->fresh()->bank_sync_provider);
        $this->assertNull($never->fresh()->bank_sync_provider);
    }

    /** Someone who has moved on and still has a draining connection is not pulled back by a second run. */
    public function test_keep_live_never_overwrites_an_assignment(): void
    {
        $moved = $this->userWith('old', BankConnectionStatus::Active);
        $moved->forceFill(['bank_sync_provider' => 'fake'])->save();

        $this->artisan('finuoso:bank-provider old --keep-live')->expectsOutput('Kept 0 users on Old Bridge.');

        $this->assertSame('fake', $moved->fresh()->bank_sync_provider);
    }

    public function test_a_dry_run_counts_and_changes_nothing(): void
    {
        $user = $this->userWith('old', BankConnectionStatus::Active);

        $this->artisan('finuoso:bank-provider old --keep-live --dry-run')
            ->expectsOutput('Would keep 1 user on Old Bridge.')
            ->assertSuccessful();

        $this->assertNull($user->fresh()->bank_sync_provider);
    }

    public function test_one_user_is_put_on_a_provider_and_returned_to_the_default(): void
    {
        config()->set('finuoso.bank_sync.provider', 'fake');
        $user = User::factory()->create();

        $this->artisan("finuoso:bank-provider old {$user->email}")
            ->expectsOutput("New connections for {$user->email} now go through Old Bridge.")
            ->assertSuccessful();
        $this->assertSame('old', $user->fresh()->bank_sync_provider);

        $this->artisan("finuoso:bank-provider default {$user->email}")
            ->expectsOutput("New connections for {$user->email} now go through Fake Bank.")
            ->assertSuccessful();
        $this->assertNull($user->fresh()->bank_sync_provider);
    }

    /** It would fall back to the default without a word, so writing it would only look done. */
    public function test_a_provider_not_served_is_refused(): void
    {
        config()->set('finuoso.bank_sync.providers.old.enabled', false);
        $user = $this->userWith('old', BankConnectionStatus::Active);

        $this->artisan("finuoso:bank-provider old {$user->email}")->assertFailed();
        $this->artisan('finuoso:bank-provider old --keep-live')->assertFailed();
        $this->artisan("finuoso:bank-provider olde {$user->email}")
            ->expectsOutput('No bank sync provider has the key [olde].')
            ->assertFailed();

        $this->assertNull($user->fresh()->bank_sync_provider);
    }

    public function test_it_takes_one_user_or_keep_live_but_not_both(): void
    {
        $user = User::factory()->create();

        $this->artisan('finuoso:bank-provider old')->assertFailed();
        $this->artisan("finuoso:bank-provider old {$user->email} --keep-live")->assertFailed();
        $this->artisan('finuoso:bank-provider default --keep-live')->assertFailed();
        $this->artisan('finuoso:bank-provider old nobody@example.com')->assertFailed();
    }
}
