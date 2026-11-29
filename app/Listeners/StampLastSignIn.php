<?php

namespace App\Listeners;

use Illuminate\Auth\Events\Login;

/**
 * Records when a user last signed in to the web app, for the email digest:
 * it mails only someone who has gone quiet, since anyone signing in already
 * sees every nudge and prompt in the app (docs/prompt-rules.md).
 *
 * Every web sign-in path ends in Login (QueueSignInPrompt's list). The API's
 * bearer guard fires none, so a phone in daily use does not count as a visit;
 * that is deliberate while the phone has no nudges of its own to show. Stamped
 * whether or not the digest is on, so turning it on finds an honest history.
 * A query update: no model events, and no updated_at moved by a sign-in.
 */
class StampLastSignIn
{
    public function handle(Login $event): void
    {
        if ($event->guard !== 'web') {
            return;
        }

        $event->user->newQuery()->whereKey($event->user->getAuthIdentifier())
            ->toBase()->update(['last_sign_in_at' => now()]);
    }
}
