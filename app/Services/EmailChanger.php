<?php

namespace App\Services;

use App\Events\EmailChanged;
use App\Events\EmailChangeRequested;
use App\Mail\EmailChangedNotice;
use App\Mail\EmailChangeMail;
use App\Models\EmailChange;
use App\Models\Invitation;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;

/**
 * The one writer of a user's email address after sign-up: ask, confirm from the
 * new inbox, tell the old one. See the email-change rule in docs/user-accounts.md.
 *
 * Nothing that lets a person in is keyed on the address at link time — Google
 * matches its own subject id, a passkey handle is an HMAC of the user id, and
 * Passport keys on user_id — so moving it breaks no way in. What is keyed on it
 * is a password reset, which is why a change deletes the old address's tokens.
 */
class EmailChanger
{
    /** The form's address in the shape every address is stored: trimmed, lowercased. */
    public static function normalize(string $email): string
    {
        return Str::lower(trim($email));
    }

    /**
     * Send a confirmation link to `$email`, replacing any pending change. An
     * address that belongs to somebody else — a user, a pending invitation, a
     * honey account — sends nothing and records nothing, and the caller answers
     * exactly as it does when a link went out, so this form cannot be used to
     * learn which addresses have accounts. Returns whether a link was sent, for
     * tests and the log, never for the response.
     */
    public function request(User $user, string $email): bool
    {
        $email = self::normalize($email);

        if ($this->taken($email, $user)) {
            return false;
        }

        [, $plainToken] = EmailChange::issue($user, $email);

        Mail::to($email)->send(new EmailChangeMail(
            $user->name,
            route('settings.security.email.show', $plainToken),
        ));

        event(new EmailChangeRequested($user, $email));

        return true;
    }

    /**
     * Move the account to the pending address. False, changing nothing, when
     * the address was taken by somebody else after the link was sent.
     */
    public function confirm(User $user, EmailChange $change): bool
    {
        $previous = $user->email;

        $changed = DB::transaction(function () use ($user, $change, $previous) {
            if ($this->taken($change->email, $user)) {
                $change->delete();

                return false;
            }

            $user->forceFill([
                'email' => $change->email,
                'email_verified_at' => now(),
            ])->save();

            // A reset link already in the old inbox would otherwise keep working
            // for an address the account no longer has.
            DB::table('password_reset_tokens')->where('email', $previous)->delete();
            $change->delete();

            return true;
        });

        if ($changed) {
            Mail::to($previous)->send(new EmailChangedNotice(self::mask($change->email)));
            event(new EmailChanged($user, $previous));
        }

        return $changed;
    }

    public function cancel(User $user): void
    {
        EmailChange::query()->where('user_id', $user->id)->delete();
    }

    /**
     * `jo***@example.com`: enough for the old inbox's owner to recognise their
     * own new address, not enough to hand a stranger who reads that inbox the
     * address the account moved to.
     */
    public static function mask(string $email): string
    {
        [$local, $domain] = array_pad(explode('@', $email, 2), 2, '');

        return mb_substr($local, 0, min(2, max(1, mb_strlen($local) - 1))).'***@'.$domain;
    }

    private function taken(string $email, User $user): bool
    {
        return User::query()->whereKeyNot($user->id)->whereRaw('lower(email) = ?', [$email])->exists()
            || Invitation::query()->valid()->where('email', $email)->exists()
            || in_array($email, config('finuoso.alerts.honey_emails', []), true);
    }
}
