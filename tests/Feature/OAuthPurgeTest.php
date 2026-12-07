<?php

namespace Tests\Feature;

use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * passport:purge must never drop an access token's row while its refresh token
 * can still be used: the row is how ConnectedApps finds the connection, so an
 * app that lost it could still refresh but could no longer be disconnected.
 */
class OAuthPurgeTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_purge_keeps_rows_for_the_refresh_lifetime_plus_a_week(): void
    {
        $purge = collect(app(Schedule::class)->events())
            ->first(fn ($event) => str_contains((string) $event->command, 'passport:purge'));

        $this->assertNotNull($purge, 'passport:purge is scheduled while the API is on');

        $hours = ((int) config('finuoso.api.refresh_token_days') + 7) * 24;
        $this->assertStringContainsString("--hours={$hours}", $purge->command);
    }

    public function test_the_migration_revokes_refresh_tokens_whose_access_token_is_gone(): void
    {
        [$user] = $this->apiToken();
        $live = DB::table('oauth_access_tokens')->where('user_id', $user->id)->value('id');
        $liveRefresh = 'live-refresh';
        $orphan = 'orphan-refresh';

        DB::table('oauth_refresh_tokens')->insert([
            ['id' => $liveRefresh, 'access_token_id' => $live, 'revoked' => false, 'expires_at' => now()->addDays(20)],
            ['id' => $orphan, 'access_token_id' => 'purged-access-token', 'revoked' => false, 'expires_at' => now()->addDays(20)],
        ]);

        (require database_path('migrations/2026_12_06_000001_revoke_orphaned_oauth_refresh_tokens.php'))->up();

        $this->assertTrue((bool) DB::table('oauth_refresh_tokens')->where('id', $orphan)->value('revoked'));
        $this->assertFalse((bool) DB::table('oauth_refresh_tokens')->where('id', $liveRefresh)->value('revoked'));
    }
}
