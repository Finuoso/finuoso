<?php

namespace Tests\Unit;

use App\BankSync\ProviderRegistry;
use App\Models\User;
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;
use Tests\Support\FakeBankProvider;
use Tests\TestCase;

/**
 * The offered-and-served rule in docs/bank-sync-rules.md: one provider takes
 * each user's new connections, and every provider still switched on keeps its
 * old ones.
 */
class ProviderRegistryTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config()->set('finuoso.bank_sync.enabled', true);
        config()->set('finuoso.bank_sync.provider', 'fake');
        config()->set('finuoso.bank_sync.providers', ['fake' => ['enabled' => true], 'retiring' => ['enabled' => true]]);
    }

    /** Nobody the operator has assigned a provider: the instance's applies. */
    private function user(?string $assigned = null): User
    {
        return (new User)->forceFill(['bank_sync_provider' => $assigned]);
    }

    private function registry(): ProviderRegistry
    {
        return new ProviderRegistry($this->app, ['fake' => FakeBankProvider::class, 'retiring' => FakeBankProvider::class]);
    }

    public function test_nothing_is_offered_or_served_while_bank_sync_is_off(): void
    {
        config()->set('finuoso.bank_sync.enabled', false);

        $this->assertNull($this->registry()->offered($this->user()));
        $this->assertSame([], $this->registry()->served());
    }

    public function test_exactly_the_named_provider_is_offered_and_every_switched_on_one_is_served(): void
    {
        $registry = $this->registry();

        $this->assertSame($registry->get('fake'), $registry->offered($this->user()));
        $this->assertSame(['fake', 'retiring'], array_keys($registry->served()));
    }

    /** A pivot: the new provider is named, the old one keeps its connections until switched off. */
    public function test_a_retiring_provider_is_served_but_not_offered_until_switched_off(): void
    {
        config()->set('finuoso.bank_sync.provider', 'retiring');
        config()->set('finuoso.bank_sync.providers.fake.enabled', true);
        $this->assertSame(['fake', 'retiring'], array_keys($this->registry()->served()));

        config()->set('finuoso.bank_sync.providers.fake.enabled', false);
        $this->assertSame(['retiring'], array_keys($this->registry()->served()));
    }

    /** A user kept on a retiring provider connects through it while it is served. */
    public function test_a_provider_assigned_to_a_user_is_offered_to_them_alone(): void
    {
        $registry = $this->registry();

        $this->assertSame($registry->get('retiring'), $registry->offered($this->user('retiring')));
        $this->assertSame($registry->get('fake'), $registry->offered($this->user()));
    }

    /** Switching the retiring provider off is what ends it: its users fall back to the instance's. */
    public function test_an_assigned_provider_no_longer_served_falls_back_to_the_instances(): void
    {
        config()->set('finuoso.bank_sync.providers.retiring.enabled', false);
        $registry = $this->registry();

        $this->assertSame($registry->get('fake'), $registry->offered($this->user('retiring')));
        $this->assertSame($registry->get('fake'), $registry->offered($this->user('long-gone')));
    }

    public function test_the_offered_provider_needs_its_own_switch_on(): void
    {
        config()->set('finuoso.bank_sync.providers.fake.enabled', false);

        $this->assertNull($this->registry()->offered($this->user()));
    }

    /**
     * The per-user credential rule's other half: a provider that needs
     * application credentials the operator has not supplied is neither
     * offered nor served, however it is switched.
     */
    public function test_a_provider_missing_its_application_credentials_is_not_offered_or_served(): void
    {
        $fake = new FakeBankProvider;
        $fake->configured = false;
        $this->app->instance(FakeBankProvider::class, $fake);

        $this->assertNull($this->registry()->offered($this->user()));
        $this->assertSame([], $this->registry()->served());
    }

    public function test_a_misnamed_provider_offers_nothing_and_says_so_once(): void
    {
        config()->set('finuoso.bank_sync.provider', 'simplefim');
        Log::spy();
        $registry = $this->registry();

        $this->assertNull($registry->offered($this->user()));
        $this->assertNull($registry->offered($this->user()));

        Log::shouldHaveReceived('warning')->once()->withArgs(fn (string $message) => str_contains($message, '[simplefim]'));
    }

    /**
     * A connection made through a provider later switched off still has to
     * resolve its adapter — to revoke it, if nothing else.
     */
    public function test_a_switched_off_provider_still_resolves(): void
    {
        config()->set('finuoso.bank_sync.enabled', false);

        $this->assertInstanceOf(FakeBankProvider::class, $this->registry()->get('fake'));
    }

    public function test_an_unknown_key_is_refused(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->registry()->get('nope');
    }
}
