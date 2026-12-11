<?php

namespace App\Console\Commands;

use App\Models\Invitation;
use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Creates the honey account that App\Listeners\AlertOnHoneyAccount watches: a
 * real users row that nobody uses. It is a command and not a seeder or migration
 * because the address must never appear in the repository. Its whole value is
 * that the users table is the one place anyone could learn it.
 *
 * The password is random and never shown, so nobody can sign in as this account
 * by knowing it, including the operator. It is an ordinary non-admin account with
 * no suspension, so a copy of the table shows nothing that marks it as a decoy.
 *
 * Nor does a copy of the whole database. Every real account arrives through an
 * accepted invitation, so a user with none behind it is the one row a full dump
 * cannot explain. The command therefore writes the invitation an acceptance would
 * have left: sent a little earlier by whoever sent the last one, accepted the
 * moment the user row appeared. See the hosting operator's tripwire notes.
 *
 * The address is asked for, never taken as an argument. An argument lands in the
 * operator's shell history, in `ps`, and in the `docker exec` event the host
 * watchdog pushes off the box: three copies of the one thing that must exist
 * only in the users table.
 */
class HoneyAccount extends Command
{
    protected $signature = 'finuoso:honey-account
                            {--name= : Display name for the row (defaults to one derived from the address)}';

    protected $description = 'Create a honey account: a decoy user whose sign-in attempts mean the users table leaked';

    public function handle(): int
    {
        $email = strtolower(trim((string) $this->secret(
            'Honey address (a plausible one on a domain you control, forwarded to you; not echoed)'
        )));

        if (! filter_var($email, FILTER_VALIDATE_EMAIL)) {
            $this->error('That is not a valid email address.');

            return self::FAILURE;
        }

        $existing = User::query()->where('email', $email)->first();

        if ($existing !== null && ! $this->replaceable($existing)) {
            $this->error('A user with that address already exists.');

            return self::FAILURE;
        }

        // A honey account made before the invitation existed is still marked by its
        // absence. It holds no data, so the honest repair is a fresh row.
        if ($existing !== null && ! $this->confirm(
            'That address is an armed honey account with no invitation behind it, which singles it out '
            .'in a full database dump. Delete it and create it again?'
        )) {
            return self::FAILURE;
        }

        $name = $this->option('name')
            ?: $existing?->name
            ?: Str::of(Str::before($email, '@'))->replace(['.', '_', '-'], ' ')->title()->toString();

        DB::transaction(function () use ($existing, $email, $name) {
            $existing?->delete();

            $acceptedAt = now();

            // forceFill for email_verified_at, which is not fillable. The password goes
            // through the `hashed` cast, and the plaintext is dropped right here.
            (new User)->forceFill([
                'name' => $name,
                'email' => $email,
                'password' => Str::password(64),
                'email_verified_at' => $acceptedAt,
                'created_at' => $acceptedAt,
                'updated_at' => $acceptedAt,
            ])->save();

            $this->writeInvitation($email, $acceptedAt);
        });

        $this->info($existing !== null ? 'Honey account recreated.' : 'Honey account created.');

        if (! in_array($email, config('finuoso.alerts.honey_emails', []), true)) {
            $this->warn('It is not armed yet. Add it to ALERT_HONEY_EMAILS in this environment\'s .env and '
                .'recreate app/queue/scheduler, or nothing watches it.');
        }

        $this->line('Never write this address anywhere else: not in the repo, not in a ticket, not in a mail.');

        return self::SUCCESS;
    }

    /**
     * Only a row that is already this environment's honey account, and still lacks
     * its invitation, may be replaced. Anything else under that address is a person.
     */
    private function replaceable(User $user): bool
    {
        return in_array($user->email, config('finuoso.alerts.honey_emails', []), true)
            && ! $user->is_admin
            && ! Invitation::query()->where('email', $user->email)->exists();
    }

    /**
     * The row InviteAcceptController leaves behind, shaped so nothing in it reads as
     * made after the fact: the sender copies the table's own latest invitation (a
     * console invite has none), and the send time falls before the acceptance but
     * never before the latest invitation, so ids still rise with dates.
     */
    private function writeInvitation(string $email, Carbon $acceptedAt): void
    {
        $latest = Invitation::query()->latest('id')->first();

        $invitedBy = $latest !== null
            ? $latest->invited_by
            : User::query()->where('is_admin', true)->orderBy('id')->value('id');

        $invitedAt = $acceptedAt->copy()->subMinutes(random_int(20, 2 * 24 * 60));

        if ($latest !== null && $invitedAt->lt($latest->created_at)) {
            $floor = $latest->created_at->copy();
            $invitedAt = $floor->addSeconds(random_int(0, max(0, (int) $floor->diffInSeconds($acceptedAt))));
        }

        $invitation = new Invitation([
            'email' => $email,
            // Accepted, so scopeValid() never matches it; the plaintext never existed.
            'token' => hash('sha256', Str::random(40)),
            'invited_by' => $invitedBy,
            'expires_at' => $invitedAt->copy()->addDays(Invitation::LIFETIME_DAYS),
            'accepted_at' => $acceptedAt,
        ]);

        $invitation->created_at = $invitedAt;
        $invitation->updated_at = $acceptedAt;
        $invitation->save();
    }
}
