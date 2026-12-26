<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Which access token a spent refresh token was exchanged for, while nobody has
 * used that access token yet: what lets an app whose answer was lost ask again.
 * App\Services\RefreshRetries owns the rows; the lost-answer rule in
 * docs/api-rules.md says why.
 *
 * Its own table rather than a column on oauth_refresh_tokens, for two reasons.
 * passport:purge deletes a spent refresh token's row every day, which would end
 * the retry overnight, when a phone is most likely to need it. And a release
 * rolled back past this one simply ignores the table: the spent token is
 * revoked in Passport's own row, so older code refuses it as it always did.
 *
 * Ids only, with no foreign keys, like Passport's own tables.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('oauth_refresh_retries', function (Blueprint $table) {
            $table->char('refresh_token_id', 80)->primary();
            $table->char('access_token_id', 80)->index();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('oauth_refresh_retries');
    }
};
