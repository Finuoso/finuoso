<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('user_settings', function (Blueprint $table) {
            // Defaults to the order every picker already used, so an existing
            // user sees no change until they choose otherwise. Keep in step with
            // UserSetting::$attributes.
            $table->string('category_sort', 16)->default('grouped')->after('density');
        });
    }

    public function down(): void
    {
        Schema::table('user_settings', function (Blueprint $table) {
            $table->dropColumn('category_sort');
        });
    }
};
