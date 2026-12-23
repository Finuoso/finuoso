<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The widget types a reader has taken off their dashboard, so guidance never
 * suggests one back (App\Guidance\Rules\WidgetSuggestionRule). Removing a widget
 * deletes its row, so until now nothing remembered it.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('user_settings', function (Blueprint $table) {
            $table->json('removed_widgets')->nullable()->after('dashboard_hint_dismissed_at');
        });
    }

    public function down(): void
    {
        Schema::table('user_settings', fn (Blueprint $table) => $table->dropColumn('removed_widgets'));
    }
};
