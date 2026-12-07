<?php

namespace Tests\Feature;

use App\Enums\LimitState;
use App\Models\BankConnection;
use App\Models\User;
use App\Services\KeyRingAudit;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Encryption\Encrypter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * finuoso:rotate-key and the key check behind the status page: every stored
 * secret (App\Support\EncryptedColumns) classified by the key that opens it,
 * and the ones only an old key opens moved onto the current one.
 */
class RotateKeyTest extends TestCase
{
    use RefreshDatabase;

    private string $old;

    private string $new;

    protected function setUp(): void
    {
        parent::setUp();
        $this->old = 'base64:'.base64_encode(Encrypter::generateKey('aes-256-cbc'));
        $this->new = 'base64:'.base64_encode(Encrypter::generateKey('aes-256-cbc'));
    }

    private function encrypter(string $key): Encrypter
    {
        return new Encrypter(base64_decode(substr($key, 7)), 'aes-256-cbc');
    }

    /** Rows written while $key was APP_KEY, in the shapes their writers use. */
    private function storeUnder(string $key): array
    {
        $crypt = $this->encrypter($key);
        $user = User::factory()->create();
        DB::table('users')->where('id', $user->id)->update([
            'two_factor_secret' => $crypt->encrypt('TOTPSECRET'),
            'two_factor_recovery_codes' => $crypt->encrypt(json_encode(['code-1', 'code-2'])),
        ]);
        $connection = (new BankConnection(['provider' => 'simplefin', 'label' => 'Bank']))->forceFill(['user_id' => $user->id]);
        $connection->credentials = [];
        $connection->saveQuietly();
        DB::table('bank_connections')->where('id', $connection->id)->update([
            'credentials' => $crypt->encryptString(json_encode(['access_url' => 'https://bridge.example/x', 'username' => 'u'])),
        ]);

        return [$user, $connection];
    }

    private function rotateTo(string $key, array $previous): void
    {
        config()->set('app.key', $key);
        config()->set('app.previous_keys', $previous);
    }

    public function test_values_under_a_previous_key_are_re_encrypted_under_the_current_one(): void
    {
        [$user, $connection] = $this->storeUnder($this->old);
        $this->rotateTo($this->new, [$this->old]);

        $this->artisan('finuoso:rotate-key')
            ->expectsOutputToContain('Re-encrypted 3 values under the current key.')
            ->expectsOutputToContain('APP_PREVIOUS_KEYS can be emptied')
            ->assertSuccessful();

        $now = $this->encrypter($this->new);
        $row = DB::table('users')->find($user->id);
        $this->assertSame('TOTPSECRET', $now->decrypt($row->two_factor_secret));
        $this->assertSame(['code-1', 'code-2'], json_decode($now->decrypt($row->two_factor_recovery_codes), true));
        $this->assertSame('u', json_decode($now->decryptString(DB::table('bank_connections')->find($connection->id)->credentials), true)['username']);

        // With the old key gone, the model still reads its credential.
        $this->rotateTo($this->new, []);
        $this->app->forgetInstance('encrypter');
        Crypt::clearResolvedInstance('encrypter');
        Model::encryptUsing($this->app->make('encrypter'));
        $this->assertSame('u', BankConnection::query()->find($connection->id)->credentials['username']);
        Model::encryptUsing(null);
    }

    public function test_nothing_under_an_old_key_means_nothing_to_do(): void
    {
        $this->storeUnder($this->new);
        $this->rotateTo($this->new, [$this->old]);

        $this->artisan('finuoso:rotate-key')
            ->expectsOutputToContain('Nothing is encrypted under a previous key.')
            ->assertSuccessful();
    }

    public function test_it_refuses_while_a_value_opens_under_no_configured_key(): void
    {
        $lost = 'base64:'.base64_encode(Encrypter::generateKey('aes-256-cbc'));
        [$user] = $this->storeUnder($lost);
        $this->storeUnder($this->old);
        $this->rotateTo($this->new, [$this->old]);
        $before = DB::table('users')->orderBy('id')->pluck('two_factor_secret')->all();

        $this->artisan('finuoso:rotate-key')
            ->expectsOutputToContain('3 values decrypt under no configured key.')
            ->assertFailed();
        $this->assertSame($before, DB::table('users')->orderBy('id')->pluck('two_factor_secret')->all(), 'nothing was rewritten');

        $this->artisan('finuoso:rotate-key', ['--force' => true])
            ->expectsOutputToContain('Re-encrypted 3 values under the current key.')
            ->assertSuccessful();
        $this->assertSame($before[0], DB::table('users')->find($user->id)->two_factor_secret, 'an unreadable value is left exactly as it was');

        $health = app(KeyRingAudit::class)->inspect();
        $this->assertSame([0, 3], [$health->total('previous'), $health->total('unreadable')]);
    }

    public function test_a_dry_run_changes_nothing(): void
    {
        [$user] = $this->storeUnder($this->old);
        $this->rotateTo($this->new, [$this->old]);
        $before = DB::table('users')->find($user->id)->two_factor_secret;

        $this->artisan('finuoso:rotate-key', ['--dry-run' => true])
            ->expectsOutputToContain('3 values would be re-encrypted under the current key.')
            ->assertSuccessful();

        $this->assertSame($before, DB::table('users')->find($user->id)->two_factor_secret);
    }

    public function test_the_audit_grades_what_it_finds_and_counts_only(): void
    {
        $this->storeUnder($this->new);
        $this->rotateTo($this->new, []);
        $this->assertSame(LimitState::Ok, app(KeyRingAudit::class)->inspect(25)->state());

        $this->storeUnder($this->old);
        $this->rotateTo($this->new, [$this->old]);
        $health = app(KeyRingAudit::class)->inspect(25);
        $this->assertSame(LimitState::Watch, $health->state());
        $this->assertSame('3 stored secrets are still encrypted under a previous key.', $health->headline());
        $this->assertStringNotContainsString('TOTPSECRET', json_encode($health->toArray()));

        $this->rotateTo($this->new, ['not-a-key']);
        $health = app(KeyRingAudit::class)->inspect(25);
        $this->assertSame([1, LimitState::Critical], [$health->malformedPreviousKeys, $health->state()]);
    }

    public function test_a_sample_reads_only_the_newest_rows(): void
    {
        $this->storeUnder($this->old);
        $this->storeUnder($this->new);
        $this->rotateTo($this->new, []);

        $health = app(KeyRingAudit::class)->inspect(1);

        $this->assertTrue($health->sampled);
        $this->assertSame([1, 1, 0], [$health->columns['users.two_factor_secret']['checked'], $health->columns['users.two_factor_secret']['current'], $health->total('unreadable')]);
        $this->assertSame(3, app(KeyRingAudit::class)->inspect()->total('unreadable'), 'a full read finds the older rows');
    }

    public function test_passkeys_left_on_the_app_key_are_flagged(): void
    {
        $this->rotateTo($this->new, []);
        config()->set('passkeys.user_handle_secret', $this->new);

        $health = app(KeyRingAudit::class)->inspect(25);

        $this->assertSame([LimitState::Watch, 'Passkeys depend on APP_KEY.'], [$health->state(), $health->headline()]);
        $this->artisan('finuoso:rotate-key')->expectsOutputToContain('PASSKEYS_USER_HANDLE_SECRET is unset')->assertSuccessful();
    }

    public function test_a_blank_passkey_secret_is_flagged_as_advice(): void
    {
        config()->set('passkeys.user_handle_secret', '');

        $health = app(KeyRingAudit::class)->inspect(25);

        $this->assertTrue($health->passkeyHandleSecretBlank);
        $this->assertFalse($health->passkeyHandleFollowsAppKey);
        $this->assertSame([LimitState::Watch, 'The passkey handle secret is blank.'], [$health->state(), $health->headline()]);
        $this->assertStringContainsString('leave it blank', (string) $health->advice());
    }

    public function test_a_set_passkey_secret_is_not_flagged(): void
    {
        config()->set('passkeys.user_handle_secret', 'a-long-random-secret');

        $health = app(KeyRingAudit::class)->inspect(25);

        $this->assertFalse($health->passkeyHandleSecretBlank);
        $this->assertFalse($health->passkeyHandleFollowsAppKey);
    }

    public function test_the_status_page_raises_a_banner_for_an_unreadable_secret(): void
    {
        $this->signInAsAdmin();
        $lost = 'base64:'.base64_encode(Encrypter::generateKey('aes-256-cbc'));
        $this->storeUnder($lost);
        $this->rotateTo((string) config('app.key'), []);
        config()->set('finuoso.status.cache_ttl', 0);

        $this->get('/settings/status')->assertOk()
            ->assertSee('cannot be decrypted with any configured key')
            ->assertSee('text-bg-danger', false);
    }
}
