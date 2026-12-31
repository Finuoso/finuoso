<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * `by_hand` marks a due date whose match the reader undid, so the next import
 * does not make the same match again (the matching rule in docs/bills-rules.md).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('bill_dates', fn (Blueprint $table) => $table->boolean('by_hand')->default(false)->after('paid_on'));
    }

    public function down(): void
    {
        Schema::table('bill_dates', fn (Blueprint $table) => $table->dropColumn('by_hand'));
    }
};
