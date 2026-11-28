<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Which door an OAuth client's tokens open: `/api/v1` (an app the operator
 * registered with `finuoso:api-client`) or `/mcp` (an assistant that
 * registered itself through dynamic client registration).
 *
 * Both kinds are public authorization-code clients with a PKCE flow, so
 * nothing else on the row tells them apart, and the MCP spec requires a
 * server to accept only tokens issued *for it* (RFC 8707). Without this a
 * self-registered client could ask for the phone's scopes and reach the
 * phone's endpoints, turning dynamic registration into an open API. Existing
 * rows are all operator-registered, hence the default. App\Enums\ClientAudience.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('oauth_clients', function (Blueprint $table) {
            $table->string('audience', 16)->default('api')->after('grant_types');
        });
    }

    public function down(): void
    {
        Schema::table('oauth_clients', function (Blueprint $table) {
            $table->dropColumn('audience');
        });
    }
};
