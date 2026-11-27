<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Where a tracking figure came from — see App\Enums\TrackingSource.
 *
 * Defaults to 0 (Manual), which is the honest reading of every row that
 * predates this column: the tracking CSV importer existed, but nothing else
 * wrote these rows, and a figure the user put in by either route is measured
 * rather than estimated. The backfill wizard is the first writer that produces
 * something a reader might want to discount.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('tracking_entries', function (Blueprint $table) {
            $table->unsignedTinyInteger('source')->default(0)->after('amount');
        });
    }

    public function down(): void
    {
        Schema::table('tracking_entries', function (Blueprint $table) {
            $table->dropColumn('source');
        });
    }
};
