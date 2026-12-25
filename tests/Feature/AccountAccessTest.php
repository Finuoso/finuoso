<?php

namespace Tests\Feature;

use App\BankSync\ProviderRegistry;
use App\Contracts\AccountAccess;
use App\Enums\AccountType;
use App\Enums\BankConnectionStatus;
use App\Enums\EmailList;
use App\Models\Account;
use App\Models\BankConnection;
use App\Models\User;
use App\Support\OpenAccess;
use App\Support\RecentAuthentication;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\FakeBankProvider;
use Tests\Support\ReadOnlyAccess;
use Tests\TestCase;

/**
 * The access seam in docs/access-rules.md: core asks AccountAccess whether an
 * account may write, and a read-only answer refuses every write but the exits.
 *
 * Core ships OpenAccess, which never refuses, so these tests bind a fake that
 * makes accounts read-only, the way a billing package would for a lapsed
 * subscription. What they hold to is the promise the seam makes to an owner:
 * every page still opens, and nothing a package adds can stand between them
 * and signing out, securing the account, exporting or closing it.
 */
class AccountAccessTest extends TestCase
{
    use RefreshDatabase;

    private function readOnly(): void
    {
        $this->app->instance(AccountAccess::class, new ReadOnlyAccess);
    }

    private function accountForm(): array
    {
        return [
            'name' => 'Emergency Savings',
            'type' => AccountType::Savings->value,
            'starting_balance' => 1500,
            'started_on' => '2026-01-01',
            'active' => 1,
        ];
    }

    public function test_core_binds_the_open_default_and_it_never_refuses(): void
    {
        $access = app(AccountAccess::class);

        $this->assertInstanceOf(OpenAccess::class, $access);
        $this->assertFalse($access->levelFor(User::factory()->create())->isReadOnly());
    }

    public function test_with_the_default_a_write_goes_through(): void
    {
        $this->signIn();

        $this->post('/accounts', $this->accountForm())->assertRedirect('/accounts');

        $this->assertSame(1, Account::query()->count());
    }

    /** @return array<string, array{0: string}> */
    public static function pages(): array
    {
        return [
            'dashboard' => ['/dashboard'],
            'budget planner' => ['/budget'],
            'tracking worksheet' => ['/tracking'],
            'savings goals' => ['/savings-goals'],
            'accounts' => ['/accounts'],
            'settings: general' => ['/settings/general'],
            'settings: security' => ['/settings/security'],
            'settings: data' => ['/settings/data'],
        ];
    }

    #[DataProvider('pages')]
    public function test_a_read_only_account_still_opens_every_page(string $path): void
    {
        $this->readOnly();
        $this->signIn();

        $this->get($path)->assertOk();
    }

    public function test_the_data_export_still_downloads(): void
    {
        // The export is the exit that matters most to someone who is leaving,
        // and it is a GET, so the seam never looks at it.
        $this->readOnly();
        $this->signIn();
        RecentAuthentication::stamp();

        $this->get('/settings/data/export.json')->assertOk();
    }

    public function test_a_form_write_is_refused_with_the_message_and_changes_nothing(): void
    {
        $this->readOnly();
        $this->signIn();

        $this->from('/accounts')->post('/accounts', $this->accountForm())
            ->assertRedirect('/accounts')
            ->assertSessionHas('status', ReadOnlyAccess::MESSAGE);

        $this->assertSame(0, Account::query()->count());
    }

    public function test_a_json_write_from_the_page_gets_a_403_with_the_message(): void
    {
        // resources/js/api.js shows a 4xx's message, so the page tells the
        // person why rather than failing quietly.
        $this->readOnly();
        $this->signIn();

        $this->postJson('/accounts', $this->accountForm())
            ->assertForbidden()
            ->assertJsonPath('message', ReadOnlyAccess::MESSAGE);

        $this->assertSame(0, Account::query()->count());
    }

    public function test_an_api_write_gets_a_403_with_the_read_only_code(): void
    {
        $this->readOnly();
        [$user, $token] = $this->apiToken();
        $account = Account::factory()->for($user)->create();

        $this->withToken($token)->postJson("/api/v1/accounts/{$account->id}/transactions", [
            'date' => '2026-10-26', 'payee' => 'Corner Cafe', 'amount' => '4.50', 'direction' => 'outflow',
        ])->assertForbidden()
            ->assertJsonPath('code', 'read_only')
            ->assertJsonPath('message', ReadOnlyAccess::MESSAGE);

        $this->assertSame(0, $account->transactions()->count());
    }

    public function test_an_api_read_still_answers(): void
    {
        $this->readOnly();
        [, $token] = $this->apiToken();

        $this->withToken($token)->getJson('/api/v1/me')->assertOk();
    }

    public function test_signing_in_is_not_a_write_the_seam_refuses(): void
    {
        // Nobody is signed in when the form posts, so there is no account to
        // ask about; a lapsed customer has to be able to get in to see the
        // banner at all.
        $this->readOnly();
        User::factory()->create(['email' => 'lapsed@example.test', 'password' => Hash::make('the-password')]);

        $this->post('/login', ['email' => 'lapsed@example.test', 'password' => 'the-password']);

        $this->assertAuthenticated();
    }

    public function test_signing_out_stays_open(): void
    {
        $this->readOnly();
        $this->signIn();

        $this->post('/logout');

        $this->assertGuest();
    }

    public function test_changing_the_password_stays_open(): void
    {
        $this->readOnly();
        $user = $this->signIn();

        $this->from('/settings/security')->put('/user/password', [
            'current_password' => 'password',
            'password' => 'new-password-123',
            'password_confirmation' => 'new-password-123',
        ])->assertRedirect('/settings/security');

        $this->assertTrue(Hash::check('new-password-123', $user->refresh()->password));
    }

    public function test_a_view_preference_stays_open(): void
    {
        // Hiding a card or switching a view changes how the data is shown,
        // not the data, so a read-only account can still arrange its pages.
        $this->readOnly();
        $this->signIn();

        $this->putJson('/settings/view-preference', ['key' => 'guidance.enabled', 'value' => false])
            ->assertSuccessful();
    }

    public function test_what_a_page_asks_for_itself_stays_open(): void
    {
        // Refused, idle-session.js takes a keep-alive for a dead session and
        // signs the reader out, which is what it was pressed to prevent.
        $this->readOnly();
        $user = $this->signIn();

        $this->postJson('/session/keep-alive')->assertSuccessful();
        $this->putJson('/settings/timezone', ['timezone' => 'America/Denver'])->assertSuccessful();

        $this->assertSame('America/Denver', $user->fresh()->settings->timezone);
    }

    public function test_unsubscribing_while_signed_in_stays_open(): void
    {
        $this->readOnly();
        $user = $this->signIn();

        $this->post(URL::signedRoute('email.unsubscribe.update', ['user' => $user->id, 'list' => EmailList::Release->value], absolute: false))
            ->assertSuccessful();

        $this->assertFalse($user->fresh()->settings->release_emails);
    }

    public function test_disconnecting_a_bank_stays_open_and_connecting_one_does_not(): void
    {
        config()->set('finuoso.bank_sync.enabled', true);
        config()->set('finuoso.bank_sync.provider', 'fake');
        config()->set('finuoso.bank_sync.providers', ['fake' => ['enabled' => true]]);
        $this->app->instance(FakeBankProvider::class, new FakeBankProvider);
        $this->app->instance(ProviderRegistry::class, new ProviderRegistry($this->app, ['fake' => FakeBankProvider::class]));
        $this->readOnly();
        $user = $this->signIn();
        $connection = new BankConnection(['provider' => 'fake', 'label' => 'My bank', 'status' => BankConnectionStatus::Active]);
        $connection->credentials = ['token' => 'tok'];
        $connection->forceFill(['user_id' => $user->id])->save();

        $this->from('/accounts')->post('/bank-connections', [])->assertRedirect('/accounts')
            ->assertSessionHas('status', ReadOnlyAccess::MESSAGE);
        $this->delete("/bank-connections/{$connection->id}")->assertRedirect(route('accounts.index'))
            ->assertSessionHas('status', fn (string $status) => str_starts_with($status, 'Disconnected'));
    }

    public function test_answering_a_nudge_from_the_app_stays_open(): void
    {
        $this->readOnly();
        [, $token] = $this->apiToken();

        // Past the seam: whatever the endpoint makes of the key is its own answer.
        $this->withToken($token)->putJson('/api/v1/guidance/no-such-rule', ['action' => 'dismiss'])
            ->assertJsonMissing(['code' => 'read_only']);
    }

    public function test_disconnecting_the_app_from_the_app_stays_open(): void
    {
        $this->readOnly();
        [, $token] = $this->apiToken();

        $this->withToken($token)->deleteJson('/api/v1/connection')->assertOk();
    }

    public function test_closing_the_account_stays_open(): void
    {
        $this->readOnly();
        $user = $this->signIn();
        $user->forceFill(['password' => bcrypt('secret-password')])->save();
        RecentAuthentication::stamp();

        $this->delete('/settings/data', ['email' => $user->email])->assertRedirect(route('login'));

        $this->assertDatabaseMissing('users', ['id' => $user->id]);
    }

    public function test_a_package_can_open_its_own_routes(): void
    {
        // A billing package appends its checkout routes here; without that a
        // lapsed customer could not pay to lift the very state they are in.
        $this->readOnly();
        config()->push('finuoso.access.always_open', 'accounts.store');
        $this->signIn();

        $this->post('/accounts', $this->accountForm())->assertRedirect('/accounts');

        $this->assertSame(1, Account::query()->count());
    }

    public function test_every_always_open_entry_names_a_real_route(): void
    {
        // A misspelt entry fails quietly the other way: the exit it meant to
        // keep open is refused, and only a read-only owner would ever notice.
        $names = collect(Route::getRoutes()->getRoutes())
            ->map(fn ($route) => $route->getName())
            ->filter()
            ->values();

        foreach (config('finuoso.access.always_open') as $pattern) {
            $this->assertTrue(
                $names->contains(fn (string $name) => Str::is($pattern, $name)),
                "finuoso.access.always_open names {$pattern}, which matches no route."
            );
        }
    }
}
