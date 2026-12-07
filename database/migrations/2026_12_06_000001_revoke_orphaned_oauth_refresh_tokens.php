<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Revoke every refresh token whose access token's row is gone.
 *
 * passport:purge used to run at its own one-week grace, which deleted an
 * expired access token's row while its refresh token (30 days by default) could
 * still be used. Passport's refresh grant reads only the refresh token's row, so
 * such a phone could still sign itself back in — yet ConnectedApps finds a
 * refresh token *through* its access token's row, so the phone was off the
 * Connected apps card and out of reach of Disconnect and of signing out
 * everywhere. The schedule now keeps the row for the refresh lifetime plus a
 * week (routes/console.php); this clears what the old grace already left.
 *
 * A revoke, not a delete, so nothing is destroyed here: the next purge drops the
 * rows. An app caught by it signs in again, which is the honest outcome — its
 * owner could not see it to keep it.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::table('oauth_refresh_tokens')
            ->where('revoked', false)
            ->whereNotExists(fn ($q) => $q->from('oauth_access_tokens')
                ->whereColumn('oauth_access_tokens.id', 'oauth_refresh_tokens.access_token_id'))
            ->update(['revoked' => true]);
    }

    public function down(): void
    {
        // Nothing to restore: which rows were orphans is not recorded, and an
        // orphan was never one its owner could disconnect.
    }
};
