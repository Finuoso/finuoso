<?php

namespace App\Console\Commands;

use App\Enums\AuthEventKind;
use App\Enums\LimitState;
use App\Mail\StatusDigestMail;
use App\Models\StatusSnapshot;
use App\Services\StatusReporter;
use App\Support\Bytes;
use App\Support\StatusReport;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Mail;
use Throwable;

/**
 * The console half of operator status reporting — see docs/status-reporting.md.
 *
 * Three jobs behind one command because they are three views of one report and
 * splitting them would mean three places that assemble it:
 *
 *   finuoso:status              print it (the tool you reach for over SSH)
 *   finuoso:status --snapshot   record today's stocks, for tomorrow's trend
 *   finuoso:status --email      mail it to the operator mailbox
 *
 * The scheduler runs `--snapshot --email` daily, and `status.digest_enabled`
 * gates *that* registration in routes/console.php rather than gating `--email`
 * here: an operator who types --email has asked for this one explicitly, and a
 * command that silently declined because of a config flag would be arguing with
 * its user. Like AnnounceRelease, it is
 * built to be safe to run repeatedly and to report-and-succeed rather than fail
 * on anything unusual: a second snapshot on the same day is inert (the unique
 * index on captured_on), and a blank ALERT_EMAIL means no mail rather than an
 * error. A scheduled task that fails noisily every night trains its reader to
 * ignore it, which costs more than the thing it was reporting.
 */
class SystemStatus extends Command
{
    protected $signature = 'finuoso:status
        {--snapshot : Record today\'s figures for the trend series}
        {--email : Mail the digest to the operator address}';

    protected $description = 'Report how this installation is doing — users, sign-ins, database and queue';

    public function handle(StatusReporter $reporter): int
    {
        // Always the uncached report: a figure an operator is about to act on,
        // or file for a trend, must not be up to a minute old because a browser
        // happened to load the page first.
        $report = $reporter->report();

        $this->render($report);

        if ($this->option('snapshot')) {
            $this->snapshot($report);
        }

        if ($this->option('email')) {
            $this->email($report);
        }

        return self::SUCCESS;
    }

    private function render(StatusReport $report): void
    {
        $this->newLine();
        $this->line('  <fg=gray>'.$report->generatedAt->format('D j M Y, H:i').' UTC · v'
            .$report->build['version'].' · '.$report->build['environment'].'</>');
        $this->newLine();

        $this->line('  <options=bold>People</>');
        $this->table(['', 'Today', '7 days'], [
            ['Users (total '.number_format($report->usersTotal).')', number_format($report->usersToday), number_format($report->users7)],
            ['People signing in', number_format($report->count(AuthEventKind::DistinctLogin)), number_format($report->count7(AuthEventKind::DistinctLogin))],
            ['Sign-ins', number_format($report->count(AuthEventKind::Login)), number_format($report->count7(AuthEventKind::Login))],
            ['Failed sign-ins', number_format($report->count(AuthEventKind::FailedLogin)), number_format($report->count7(AuthEventKind::FailedLogin))],
        ]);

        $this->line('  <options=bold>Database</> '.Bytes::human($report->database->bytes)
            .' · '.($report->build['database'] ?: 'unknown'));

        if ($report->bytesPerDay7 !== null) {
            $this->line('  Growing '.Bytes::human(abs($report->bytesPerDay7)).' a day');
        }

        if ($report->daysToBufferPool !== null) {
            $this->line('  About '.number_format($report->daysToBufferPool).' days before it outgrows the buffer pool');
        }

        $this->newLine();
        $this->line('  <options=bold>Limits</>');

        foreach ($report->limits as $limit) {
            $color = match ($limit->state()->value) {
                'critical' => 'red',
                'watch' => 'yellow',
                default => 'green',
            };

            $this->line(sprintf(
                '  <fg=%s>%-7s</> %s — %s%s',
                $color,
                $limit->state()->label(),
                $limit->name,
                $limit->formattedValue(),
                $limit->formattedCeiling() ? ' / '.$limit->formattedCeiling() : '',
            ));
        }

        $this->newLine();
        $this->line('  <options=bold>Queue</> '.number_format($report->jobsPending).' waiting, '
            .number_format($report->jobsFailed).' failed');

        $backup = $report->backup;

        $this->newLine();
        $this->line('  <options=bold>Backups</> '.($backup->isReported()
            ? ($backup->lastSuccessAt?->format('j M Y, H:i').' UTC · '
                .($backup->dumpBytes !== null ? Bytes::human($backup->dumpBytes) : '—').' · '
                .number_format($backup->localCopies ?? 0).' local'
                .($backup->offsiteEnabled ? ', '.number_format($backup->remoteCopies ?? 0).' offsite' : ''))
            : $backup->problem?->sentence()));

        if ($backup->verifyEnabled) {
            $this->line('  Last restore drill '
                .($backup->verifyLastSuccessAt?->format('j M Y') ?? 'never'));
        }

        if ($backup->headline() !== null) {
            $this->newLine();
            // error() and warn() split the same way the page's two alert
            // variants do, so the console and the browser grade one situation
            // identically rather than each having its own opinion.
            $backup->looksStalled()
                ? $this->error('  '.$backup->headline())
                : $this->warn('  '.$backup->headline());
        }

        if ($report->keys?->headline() !== null) {
            $this->newLine();
            // Graded as the page grades it: an unreadable secret is an error,
            // a rotation left half-done a warning.
            $report->keys->state() === LimitState::Critical
                ? $this->error('  '.$report->keys->headline())
                : $this->warn('  '.$report->keys->headline());
            $this->line('  '.$report->keys->advice());
        }

        if ($report->schedulerLooksStalled()) {
            $this->newLine();
            $this->warn('  No recent daily snapshot — is the scheduler service running?');
        }

        $this->newLine();
    }

    /**
     * Record today's stocks.
     *
     * Find-then-fill rather than create, so a re-run corrects the day instead
     * of colliding with the unique index on captured_on. A redeploy that runs
     * this again an hour later should leave the *newer* reading, because a
     * snapshot is a measurement rather than an event.
     *
     * **whereDate, not updateOrCreate on the raw value**, and this is a real
     * trap rather than a style preference. Eloquent's `date` cast writes
     * through the connection's datetime format, so the column holds
     * "2026-09-13 00:00:00" while `toDateString()` produces "2026-09-13" —
     * which on SQLite is a different string, so the match fails, the insert
     * runs, and the unique index throws. MySQL truncates to a DATE and would
     * have hidden it. whereDate compiles to date(captured_on) = ? on both
     * drivers and so cannot disagree with itself; CI's MySQL leg is what keeps
     * that true.
     */
    private function snapshot(StatusReport $report): void
    {
        $today = CarbonImmutable::now()->toDateString();

        $snapshot = StatusSnapshot::whereDate('captured_on', $today)->first()
            ?? new StatusSnapshot(['captured_on' => $today]);

        $snapshot->fill([
            'users_total' => $report->usersTotal,
            'users_created' => $report->usersToday,
            'sessions_active' => $report->sessionsActive,
            'jobs_pending' => $report->jobsPending,
            'jobs_failed' => $report->jobsFailed,
            'database_bytes' => (int) $report->database->bytes,
            // Unioned rather than replaced, so every key already written stays
            // where readers of an old row expect it. The backup state is a
            // receipt and not a column for the reason the table's own docblock
            // gives: it is never charted, and this command runs minutes after
            // the nightly dump — the least stable point in that cycle, where a
            // daily sample would oscillate between "an hour old" and "a day
            // old" and carry no information at all.
            'payload' => $report->database->toArray() + ['backup' => $report->backup->toArray()],
        ])->save();

        $this->line("  Snapshot recorded for {$today}.");
    }

    private function email(StatusReport $report): void
    {
        $to = config('finuoso.alerts.email');

        if (blank($to)) {
            $this->line('  No ALERT_EMAIL configured — digest not sent.');

            return;
        }

        try {
            Mail::to($to)->send(new StatusDigestMail(
                report: $report,
                appName: config('app.name'),
                statusUrl: route('settings.status'),
            ));

            $this->line("  Digest sent to {$to}.");
        } catch (Throwable $e) {
            // Reported, not thrown. This runs from the scheduler, where an
            // exception becomes a failed-job alert about the mail that was
            // itself trying to tell somebody something.
            $this->warn('  Could not send the digest: '.$e->getMessage());
            report($e);
        }
    }
}
