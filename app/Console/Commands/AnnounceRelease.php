<?php

namespace App\Console\Commands;

use App\Enums\EmailList;
use App\Mail\ReleaseNotesMail;
use App\Models\ReleaseAnnouncement;
use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Mail;

/**
 * Mail the running version's changelog notes to every user who has not opted out.
 *
 * Run by docker/deploy.sh once the stack is healthy, so it must be safe to run on
 * every deploy: a version is announced at most once (the unique index on
 * release_announcements.version), and anything unusual — no changelog entry, the
 * announcement gate off, an older image being rolled back to — reports itself and
 * exits SUCCESS rather than failing a deploy that is already serving traffic.
 */
class AnnounceRelease extends Command
{
    protected $signature = 'finuoso:announce-release
        {--force : Send again even if this version was already announced}
        {--dry-run : Report what would be sent, without sending or recording}';

    protected $description = "Email this version's release notes to every user who has not opted out";

    public function handle(): int
    {
        $version = config('finuoso.about.version');
        $dryRun = (bool) $this->option('dry-run');

        $release = collect(config('finuoso.about.changelog', []))
            ->firstWhere('version', $version);

        // A sha-<short> build deployed between releases carries the next
        // version with -dev on it, which has no entry. That is normal, not an error.
        if ($release === null) {
            $this->line("  No changelog entry for {$version} — nothing to announce.");

            return self::SUCCESS;
        }

        $notes = $release['notes'] ?? [];
        $announced = ReleaseAnnouncement::query()->where('version', $version)->exists();

        if ($announced && ! $this->option('force')) {
            $this->line("  v{$version} was already announced — nothing to send.");

            return self::SUCCESS;
        }

        $recipients = $this->recipients()->count();
        $optedOut = User::query()->count() - $recipients;

        $this->line(sprintf('  v%s — %d changelog %s', $version, count($notes), str('note')->plural(count($notes))));

        // The gate is off everywhere but production, so this is the path test and
        // dev take. Report and stop — crucially *without* recording, since a row
        // written here would mean turning the gate on later never sends anything.
        if (! config('finuoso.release_notes.announce') && ! $dryRun) {
            $this->line("  would queue {$recipients} ".str('email')->plural($recipients)
                .$this->skipNote($optedOut).' — ANNOUNCE_RELEASES is off, nothing sent');

            return self::SUCCESS;
        }

        if ($dryRun) {
            $this->line("  would queue {$recipients} ".str('email')->plural($recipients)
                .$this->skipNote($optedOut).' — dry run, nothing sent');

            return self::SUCCESS;
        }

        $this->recipients()->chunkById(100, function ($users) use ($version, $notes): void {
            foreach ($users as $user) {
                Mail::to($user)->send(new ReleaseNotesMail($version, $notes, EmailList::Release->unsubscribeUrl($user)));
            }
        });

        // updateOrCreate rather than create so --force on an already-announced
        // version refreshes the row instead of hitting the unique index.
        ReleaseAnnouncement::query()->updateOrCreate(
            ['version' => $version],
            ['notes_count' => count($notes), 'recipients' => $recipients, 'announced_at' => now()],
        );

        $this->line("  queued {$recipients} ".str('email')->plural($recipients).$this->skipNote($optedOut));

        return self::SUCCESS;
    }

    /**
     * Everyone except the users who turned release emails off, and any honey
     * account.
     *
     * whereDoesntHave rather than whereRelation(..., true) because User::settings()
     * is a hasOne()->withDefault(): a user who has never opened Settings has no row
     * at all, and the default is opt-in. Matching on the column directly would
     * silently exclude exactly those users.
     *
     * A honey account's address must appear in no mail (AlertOnHoneyAccount), and
     * it is left out here rather than opted out in user_settings because nobody can
     * sign in as it to do that, and a settings row on an account that has never
     * signed in is the kind of oddity that marks a decoy in a copied table.
     */
    private function recipients(): Builder
    {
        return User::query()
            ->whereNotIn('email', config('finuoso.alerts.honey_emails', []))
            ->whereDoesntHave('settings', fn (Builder $query) => $query->where('release_emails', false));
    }

    private function skipNote(int $optedOut): string
    {
        return $optedOut > 0 ? " ({$optedOut} skipped: opted out)" : '';
    }
}
