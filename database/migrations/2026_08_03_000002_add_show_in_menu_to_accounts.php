<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('accounts', function (Blueprint $table) {
            // Whether the account gets its own entry in the navbar's Accounts
            // menu. Defaults on: an existing account was reachable before this
            // column existed and should stay reachable after it.
            $table->boolean('show_in_menu')->default(true)->after('active');
        });
    }

    public function down(): void
    {
        Schema::table('accounts', function (Blueprint $table) {
            $table->dropColumn('show_in_menu');
        });
    }
};
