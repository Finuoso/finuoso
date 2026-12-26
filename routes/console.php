<?php

use App\Services\RefreshRetries;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

/*
|--------------------------------------------------------------------------
| Scheduled tasks
|--------------------------------------------------------------------------
|
| **These only run where something runs the scheduler.** Nothing in this app
| was scheduled until operator status reporting needed a daily snapshot, and
| the hosting operator's hardening checklist recorded the trap up front: a task registered here works in
| dev (`composer dev` / `schedule:work`) and does nothing at all in a deployed
| environment unless docker-compose.prod.yml carries a `scheduler` service —
| which it now does. That file lives on the deploy host, not in the image, so
| adding a task is only half the job. See the hosting operator's runbook.
|
| The silence is why the status page checks its own snapshot's age and says so:
| a scheduler that never started produces no error anywhere, only a series that
| quietly stops.
|
*/

// The digest flag is folded into the command string rather than expressed as
// ->when(), because a ->when() guard would skip the *whole* invocation — and
// the snapshot has to be taken every day regardless of whether anyone is being
// mailed about it, or the trend this page exists for has a hole in it.
//
// The clock is UTC (config/app.php), and so is every time below; the hours are
// picked to land in the middle of the night for the people using this, who are
// on US Central time. 09:10 UTC is 04:10 CDT / 03:10 CST — after the nightly
// dump (BACKUP_AT, 08:30 UTC) has finished, so the snapshot reads that night's
// backup, and the digest is waiting by morning. Off the hour because Caddy's
// renewal checks cluster at midnight and on the hour, and this shares one vCPU
// with them. Fixed UTC rather than ->timezone('America/Chicago'): a DST zone
// makes an early-morning task fire twice or not at all on the switch-over
// nights, and backup.sh's timer is UTC-only, so the two would drift apart.
Schedule::command('finuoso:status --snapshot'.(config('finuoso.status.digest_enabled') ? ' --email' : ''))
    ->dailyAt('09:10')
    ->description('Record the daily platform snapshot, and mail the operator digest when enabled');

// Nothing pruned failed_jobs before, because nothing could run a schedule. The
// status page watches that table's size against a ceiling; this is what keeps
// a long-resolved failure from counting toward it forever. 720 hours = 30 days,
// long enough that a failure is still there to investigate on Monday. Sunday
// 09:40 UTC rather than weekly()'s midnight, which is Saturday evening here.
Schedule::command('queue:prune-failed --hours=720')
    ->weeklyOn(0, '09:40')
    ->description('Drop failed jobs older than 30 days');

// Parked CSV uploads (a bank statement export each) between upload and
// confirm. The upload flow only sweeps the uploader's own folder on their next
// upload, so this catches everyone who never came back. Hourly at :35.
Schedule::command('finuoso:prune-uploads')
    ->hourlyAt(35)
    ->description('Delete parked import uploads older than a day');

// Bank sync (docs/bank-sync-rules.md). Registered only while the feature is
// on, so an install that never enabled it has nothing in schedule:list to
// wonder about. Every six hours at :25 — off the hour and clear of the 09:10
// snapshot — is only how often connections are *asked* whether they are due;
// each provider's own minimum interval decides, so this can fire more often
// than any provider allows without ever asking one too soon.
if (config('finuoso.bank_sync.enabled')) {
    Schedule::command('finuoso:bank-sync')
        ->cron('25 */6 * * *')
        ->withoutOverlapping()
        ->description('Queue a sync for every bank connection that is due');
}

// The client API and the MCP server (docs/api-rules.md): Passport keeps every
// revoked and expired token row, and a phone refreshing hourly writes a new one
// each time, so the tables only grow. passport:purge drops what can no longer be
// used. Daily at 09:50 UTC, clear of the snapshot and the weekly prune, while
// either door is open, since an install may run an assistant without the phone.
//
// Its grace is the refresh lifetime plus a week, not its own one-week default.
// An access token's row is how a connection is found (ConnectedApps), and its
// refresh token outlives it by the refresh lifetime: at the default, an app left
// alone for eight days lost its row while it could still refresh, and dropped
// off the card it is disconnected from.
if (config('finuoso.api.enabled') || config('finuoso.mcp.enabled')) {
    Schedule::command('passport:purge', ['--hours' => ((int) config('finuoso.api.refresh_token_days') + 7) * 24])
        ->dailyAt('09:50')
        ->after(fn () => app(RefreshRetries::class)->prune())
        ->description('Drop revoked and expired OAuth tokens and codes');
}

// The MCP server (docs/mcp-rules.md): every sign-in attempt registers a client,
// so one that was abandoned leaves a row behind. Hourly, because those rows are
// what the registration ceiling counts (`mcp.unclaimed_clients`), so how fast
// they go is how fast a ceiling a stranger filled empties again. At :55, clear
// of the purge at :50, which it does not depend on: a revoked token is already
// no connection by ConnectedApps' own test.
if (config('finuoso.mcp.enabled')) {
    Schedule::command('finuoso:prune-assistant-clients')
        ->hourlyAt(55)
        ->description('Delete self-registered assistant clients that hold no connection');
}

// The email digest (docs/prompt-rules.md): Mondays at 14:30 UTC, the start of
// the working morning on US Central time, so it is read rather than buried
// under the weekend's mail. Registered only while the digest is on, the
// bank-sync precedent; the command's own gate is the second half, for a run
// by hand.
if (config('finuoso.digest.enabled')) {
    Schedule::command('finuoso:send-digest')
        ->weeklyOn(1, '14:30')
        ->withoutOverlapping()
        ->description('Email the weekly digest to users who have gone quiet');
}
