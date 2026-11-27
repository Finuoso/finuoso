<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * One row a day recording what was true of the platform at that moment, so the
 * status page can say a number is *climbing* rather than only what it is now.
 * See docs/status-reporting.md.
 *
 * **The stock half of the stock/flow split.** A flow is something that happens
 * and has to be counted as it occurs — logins go in auth_event_counts. A stock
 * is something true at an instant and can be measured whenever you like: how
 * many users exist, how large the database is. The two never duplicate each
 * other, because a snapshot taken at 09:10 UTC cannot retroactively know how many
 * people signed in yesterday.
 *
 * `captured_on` is unique, which is the release_announcements.version trick:
 * a re-run, a redeploy and an operator running the command by hand are all
 * inert rather than producing a second reading for one day.
 *
 * The promoted columns are the series that get charted. `payload` is the
 * receipt — per-table sizes and the MySQL status counters — which is wanted
 * when reading one day closely and never wanted as a time series, and would be
 * a migration per metric if it were columns.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('status_snapshots', function (Blueprint $table) {
            $table->id();
            $table->date('captured_on')->unique();
            $table->unsignedInteger('users_total')->default(0);
            $table->unsignedInteger('users_created')->default(0);
            $table->unsignedInteger('sessions_active')->default(0);
            $table->unsignedInteger('jobs_pending')->default(0);
            $table->unsignedInteger('jobs_failed')->default(0);
            // Data + index bytes for the whole schema. unsignedBigInteger
            // because a 4-byte column tops out at 4 GB, which is a smaller
            // number than the 50 GB disk this is meant to warn about.
            $table->unsignedBigInteger('database_bytes')->default(0);
            $table->json('payload')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('status_snapshots');
    }
};
