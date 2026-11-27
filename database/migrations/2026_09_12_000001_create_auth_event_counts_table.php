<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * How many authentication events of each kind happened on each day — and
 * nothing else. See docs/status-reporting.md.
 *
 * **This table has no user_id column, and that absence is the feature.**
 * storage/logs/auth.log already records user_id, email and ip for every login
 * and keeps it 90 days; the sessions table already holds user_id, ip_address
 * and user_agent for every live session. The operator's status page needs
 * neither, so it is built on a structure that cannot supply them: a count is
 * not a record of anybody. AuthEventCountTest pins the missing column.
 *
 * It exists at all because the log cannot answer the question. The auth channel
 * is `daily` in dev and `single` in production (fail2ban expands its logpath
 * once at jail start — the hosting operator's runbook), so a parser tested locally reports
 * zero on the deployed host; host logrotate uses copytruncate, which drops
 * whatever is written between the copy and the truncate; and the history ends
 * after 90 rotations. Counting at the moment the event fires has none of those
 * problems.
 *
 * The column is `total` rather than `count` because the upsert's update clause
 * is a raw `total + 1`, and an unqualified `count + 1` reads against the SQL
 * function on one of the two drivers this app ships on. This row is written on
 * the login path, where a parse error is an outage.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('auth_event_counts', function (Blueprint $table) {
            $table->id();
            $table->date('on_date');
            // App\Enums\AuthEventKind — a string rather than an enum column so
            // adding a kind is one PHP case and no migration, which is how
            // every other typed-key registry in this app works.
            $table->string('kind', 32);
            $table->unsignedInteger('total')->default(0);
            $table->timestamps();

            // The upsert's conflict target. Not merely an index: it is what
            // makes concurrent logins increment one row instead of racing two
            // into existence.
            $table->unique(['on_date', 'kind']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('auth_event_counts');
    }
};
