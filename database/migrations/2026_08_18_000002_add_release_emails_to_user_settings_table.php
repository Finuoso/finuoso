<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('user_settings', function (Blueprint $table) {
            // Opt-out rather than opt-in: release notes are infrequent and are about
            // the app the user already chose to use. Keep in step with
            // UserSetting::$attributes.
            $table->boolean('release_emails')->default(true)->after('accounts_enabled');
        });
    }

    public function down(): void
    {
        Schema::table('user_settings', function (Blueprint $table) {
            $table->dropColumn('release_emails');
        });
    }
};
