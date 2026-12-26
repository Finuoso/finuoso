<?php

namespace App\Console\Commands;

use App\Enums\EmailList;
use App\Mail\DigestMail;
use App\Models\User;
use App\Services\ConnectedApps;
use App\Services\DigestComposer;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Mail;

/**
 * The weekly email digest: what guidance and the sign-in prompts would say to
 * someone who has stopped signing in, in one email. See docs/prompt-rules.md.
 *
 * Who is mailed: an account that is not suspended, has not turned the digest
 * off, and has neither signed in on the web nor used the phone app for
 * `finuoso.digest.quiet_days`. Anyone who has already sees it there, so the
 * digest is for the reader the in-app surfaces cannot reach. An account with nothing to say gets nothing.
 *
 * The gate (FINUOSO_DIGEST_ENABLED) being off reports and stops **without
 * composing or recording anything**: a row written while off would mean that
 * turning it on later never sends what it recorded (the ANNOUNCE_RELEASES
 * rule). --dry-run composes, so it can say what would go, and records nothing.
 */
class SendDigest extends Command
{
    protected $signature = 'finuoso:send-digest
        {--dry-run : Report what would be sent, without sending or recording}';

    protected $description = 'Email the weekly digest to every user who has gone quiet and has something waiting';

    public function handle(DigestComposer $composer): int
    {
        $dryRun = (bool) $this->option('dry-run');
        $quiet = $this->recipients()->count();

        if (! config('finuoso.digest.enabled') && ! $dryRun) {
            $this->line("  {$quiet} quiet ".str('account')->plural($quiet).' — FINUOSO_DIGEST_ENABLED is off, nothing composed or sent');

            return self::SUCCESS;
        }

        $sent = 0;
        $this->recipients()->chunkById(100, function ($users) use ($composer, $dryRun, &$sent): void {
            foreach ($users as $user) {
                // Every reader below resolves the signed-in user (CurrentUser,
                // ViewPreference, the registries' available()), so the digest
                // reads exactly what this user would see in the app.
                Auth::setUser($user);
                $items = $composer->compose($user);

                if ($items === []) {
                    continue;
                }

                $sent++;
                if ($dryRun) {
                    continue;
                }

                Mail::to($user->email)->queue(new DigestMail(array_map(
                    fn (array $item) => array_intersect_key($item, array_flip(['title', 'body', 'ctaLabel', 'ctaUrl'])),
                    $items,
                ), EmailList::Digest->unsubscribeUrl($user)));
                $composer->record($user, $items);
            }
        });

        Auth::forgetUser();

        $this->line(sprintf('  %s %d %s of %d quiet %s%s',
            $dryRun ? 'would queue' : 'queued',
            $sent, str('digest')->plural($sent), $quiet, str('account')->plural($quiet),
            $dryRun ? ' — dry run, nothing sent or recorded' : ''));

        return self::SUCCESS;
    }

    /**
     * Not suspended, not opted out, and quiet: no web sign-in and no phone app
     * use for quiet_days (ConnectedApps::withoutAppUseSince).
     * An account that has never signed in since the column existed counts by
     * its age instead, so an account made yesterday is not "quiet". Opted-out
     * is matched with whereDoesntHave for AnnounceRelease's reason: most users
     * have no settings row, and the default is opt-in.
     */
    private function recipients(): Builder
    {
        $cutoff = now()->subDays((int) config('finuoso.digest.quiet_days'));

        return ConnectedApps::withoutAppUseSince(User::query(), $cutoff)
            ->whereNull('suspended_at')
            ->whereNotIn('email', config('finuoso.alerts.honey_emails', []))
            ->whereDoesntHave('settings', fn (Builder $query) => $query->where('digest_emails', false))
            ->where(fn (Builder $query) => $query
                ->where('last_sign_in_at', '<', $cutoff)
                ->orWhere(fn (Builder $never) => $never->whereNull('last_sign_in_at')->where('created_at', '<', $cutoff)));
    }
}
