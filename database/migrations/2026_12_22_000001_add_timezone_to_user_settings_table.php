<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The reader's own timezone (App\Support\UserClock, the reader's-day rule in
 * docs/architecture.md). Null until the browser reports one or the reader picks
 * one, and null reads as the app's zone, which is what everyone had before.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('user_settings', function (Blueprint $table) {
            $table->string('timezone', 64)->nullable()->after('cash_flow_terms');
        });
    }

    public function down(): void
    {
        Schema::table('user_settings', fn (Blueprint $table) => $table->dropColumn('timezone'));
    }
};
