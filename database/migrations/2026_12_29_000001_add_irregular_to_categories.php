<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A line paid a few times a year rather than monthly: an annual premium, a
 * property tax bill, a holiday. Monthly totals cannot say that on their own,
 * and the year-end projection's `pace` method multiplies a single payment by
 * twelve over the months tracked, so the reader says it once here and the
 * projection stops running that method on the line (the irregular-line rule in
 * docs/budget-planner-rules.md). Defaults off: no existing line changes until
 * its owner marks it.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('categories', function (Blueprint $table) {
            $table->boolean('irregular')->default(false)->after('show_as');
        });
    }

    public function down(): void
    {
        Schema::table('categories', function (Blueprint $table) {
            $table->dropColumn('irregular');
        });
    }
};
