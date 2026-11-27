<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('user_settings', function (Blueprint $table) {
            // When the dashboard first laid out its default widgets for this user.
            // Set once: an emptied dashboard stays empty and offers Restore defaults
            // rather than quietly refilling itself on the next visit. Null in
            // UserSetting::$attributes too, so an untouched user reads as unseeded.
            $table->timestamp('dashboard_seeded_at')->nullable()->after('view_preferences');
            // When the user first changed the dashboard themselves — added, moved or
            // removed a widget, restored the defaults, or closed the tip tile. The
            // tile shows until then, and never again after, whatever the layout.
            $table->timestamp('dashboard_hint_dismissed_at')->nullable()->after('dashboard_seeded_at');
        });
    }

    public function down(): void
    {
        Schema::table('user_settings', function (Blueprint $table) {
            $table->dropColumn(['dashboard_seeded_at', 'dashboard_hint_dismissed_at']);
        });
    }
};
