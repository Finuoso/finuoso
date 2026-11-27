<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('user_settings', function (Blueprint $table) {
            // Defaults to the wording the section headings already used, so an
            // existing user sees no change until they choose otherwise. Keep in
            // step with UserSetting::$attributes.
            $table->string('cash_flow_terms', 16)->default('cash_in_out')->after('accounts_enabled');
        });
    }

    public function down(): void
    {
        Schema::table('user_settings', function (Blueprint $table) {
            $table->dropColumn('cash_flow_terms');
        });
    }
};
