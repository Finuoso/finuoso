<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * How many days ahead to speak about a bill, and whether its next due date is
 * the end of a free trial (the bill-reminder rule in docs/bills-rules.md).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('bills', function (Blueprint $table) {
            $table->boolean('trial')->default(false)->after('second_day');
            $table->unsignedSmallInteger('remind_days')->nullable()->after('trial');
        });
    }

    public function down(): void
    {
        Schema::table('bills', fn (Blueprint $table) => $table->dropColumn(['trial', 'remind_days']));
    }
};
