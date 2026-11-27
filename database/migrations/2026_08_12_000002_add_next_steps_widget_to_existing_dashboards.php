<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * One-time backfill: Next Steps at the head of every dashboard already laid out.
 *
 * A migration rather than a check in DashboardController, because the widget has
 * to behave like any other one the moment it lands. A controller that added it
 * whenever it was missing would bring it back every time it was removed, which is
 * the one behavior a dashboard widget must not have.
 *
 * New users need nothing here — WidgetRegistry::DEFAULTS leads with 'next-steps',
 * so the controller seeds it at position 1 on a first visit.
 *
 * The type key is spelled out rather than read from WidgetRegistry::TYPES: a
 * migration records what happened on one date, and must not change meaning later
 * because the registry did.
 */
return new class extends Migration
{
    public function up(): void
    {
        // Only dashboards that already exist. A user with no rows at all has never
        // opened the dashboard, and DashboardController seeds the whole of DEFAULTS
        // for them on their first visit — gated on having *no* rows. Insert one here
        // and that gate closes forever, leaving them with Next Steps and nothing else.
        $userIds = DB::table('dashboard_widgets')->distinct()->pluck('user_id')
            ->diff(DB::table('dashboard_widgets')->where('type', 'next-steps')->pluck('user_id'));

        if ($userIds->isEmpty()) {
            return;
        }

        // Shift before inserting. sort_order is 0-based and the dashboard breaks
        // ties on id, so a new row sharing sort_order 0 with an existing one sorts
        // *last* — the opposite of what this migration is for.
        DB::table('dashboard_widgets')->whereIn('user_id', $userIds->all())->increment('sort_order');

        DB::table('dashboard_widgets')->insert(
            $userIds->map(fn ($userId) => [
                'user_id' => $userId,
                'type' => 'next-steps',
                'settings' => null,
                'sort_order' => 0,
                'created_at' => now(),
                'updated_at' => now(),
            ])->all()
        );
    }

    public function down(): void
    {
        // Deliberately not reversed. Nothing in the table distinguishes a row this
        // migration added from one the user removed and then chose to add back, so
        // the honest options are "delete someone's widget" or "do nothing".
    }
};
