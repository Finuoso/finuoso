<?php

namespace Tests;

use App\Enums\ClientAudience;
use App\Models\User;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Http;
use Laravel\Passport\ClientRepository;
use Laravel\Passport\Passport;

abstract class TestCase extends BaseTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        // Every layout calls @vite, which throws ViteManifestNotFoundException
        // unless public/build/manifest.json exists — so the whole feature suite
        // depended on someone having run `npm run build` first. That is true on a
        // dev machine and false on a fresh clone and in CI, where it turned every
        // page-rendering test into a 500. Nothing here asserts on asset tags, and
        // a broken asset build is caught where it matters: release.yml fails to
        // build the image.
        $this->withoutVite();

        // RefreshDatabase resets the database between tests; nothing reset the
        // cache, and CACHE_STORE=array lives for the whole process. That was
        // harmless while the only cache use was an auth-anomaly cooldown, and is
        // not now: GuidanceEvaluator caches a snapshot under the user id, and
        // RefreshDatabase hands the next test a fresh user with the same id — so
        // one test read another's guidance and the failure pointed at the rules
        // rather than at the fixture. TwoFactorTest was already flushing by hand.
        Cache::flush();

        // Bank sync made this the first app with outbound API calls of its own.
        // A test that reaches a real provider is slow, flaky and — with a real
        // credential in a developer's .env — spends that person's request budget,
        // so every request must be faked; an unfaked one throws.
        Http::preventStrayRequests();

        // Passport signs tokens with an RSA pair that no checkout contains (a
        // deployment passes its own through PASSPORT_PRIVATE_KEY/_PUBLIC_KEY).
        // Generated once per process — a 2048-bit key costs a noticeable
        // fraction of a second, and nothing here depends on which key it is.
        [$private, $public] = self::$oauthKeys ??= self::makeOauthKeys();
        config(['passport.private_key' => $private, 'passport.public_key' => $public]);
    }

    /** @var array{0: string, 1: string}|null */
    private static ?array $oauthKeys = null;

    /** @return array{0: string, 1: string} */
    private static function makeOauthKeys(): array
    {
        $key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
        openssl_pkey_export($key, $private);

        return [$private, openssl_pkey_get_details($key)['key']];
    }

    /**
     * A registered client and an access token for it, as the mobile app would
     * hold one after the authorization-code exchange — without driving the
     * browser half, which ApiAuthTest does once, end to end. The token is a
     * real signed JWT carrying `$scopes`, so scope checks, revocation and the
     * per-token limiter all see what they would in production.
     *
     * @param  list<string>|null  $scopes  every configured scope when null
     * @return array{0: User, 1: string}
     */
    protected function apiToken(?User $user = null, ?array $scopes = null): array
    {
        $user ??= User::factory()->create();
        $scopes ??= array_keys(config('finuoso.api.scopes'));

        return [$user, $this->mintToken($user, $scopes, ClientAudience::Api)];
    }

    /**
     * An access token as an assistant connected over MCP holds one: the same
     * real JWT as apiToken()'s, minted through a client stamped for the `/mcp`
     * audience (App\Enums\ClientAudience), so the audience check and the
     * automated-client strike policy see what they would in production.
     *
     * @param  list<string>  $scopes
     */
    protected function mcpToken(User $user, array $scopes = ['read:dashboard']): string
    {
        return $this->mintToken($user, $scopes, ClientAudience::Mcp);
    }

    /** @param  list<string>  $scopes */
    private function mintToken(User $user, array $scopes, ClientAudience $audience): string
    {
        // A personal-access client is only how the test mints the token; the
        // grant is not reachable over HTTP (Passport's JSON routes stay off).
        // Passport mints with the *latest* such client, so older ones are aged
        // first: two created in the same second would otherwise tie, and a
        // phone's token could come out stamped for the assistant's door.
        Passport::client()->newQuery()->update(['created_at' => now()->subHour()]);
        $client = app(ClientRepository::class)->createPersonalAccessGrantClient('Test client', 'users');
        $client->forceFill(['audience' => $audience->value])->save();

        $token = $user->createToken('test', $scopes)->accessToken;

        // createToken marks the guard as having already resolved a user; a
        // later request must authenticate from its own header instead.
        app('auth')->forgetGuards();

        return $token;
    }

    /**
     * Create (or take) a user and authenticate the test session as them.
     */
    protected function signIn(?User $user = null): User
    {
        $user ??= User::factory()->create();
        $this->actingAs($user);

        return $user;
    }

    /**
     * An administrator who can actually reach the admin pages.
     *
     * TOTP is enrolled because RequiresTwoFactorForAdmins gates all three admin
     * groups, and `is_admin` alone now only gets you a redirect to the
     * enrollment card. The confirmation timestamp is what counts — Fortify's
     * hasEnabledTwoFactorAuthentication() reads it rather than the secret,
     * since config/fortify.php sets 'confirm' => true.
     *
     * A test that wants an administrator *without* a second factor should build
     * one by hand and say why; that is what AdminTwoFactorTest does.
     */
    protected function signInAsAdmin(?User $user = null): User
    {
        $user ??= User::factory()->create(['is_admin' => true]);

        $user->forceFill([
            'is_admin' => true,
            'two_factor_secret' => Crypt::encryptString('test-secret'),
            'two_factor_confirmed_at' => now(),
        ])->save();

        return $this->signIn($user);
    }
}
