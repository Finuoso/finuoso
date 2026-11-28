<?php

namespace App\Listeners;

use App\Services\PromptInbox;
use Illuminate\Auth\Events\Login;

/**
 * Marks the session so the next full page render may show a sign-in prompt.
 *
 * A flag rather than the prompt itself: a sign-in is answered by a redirect,
 * and deciding here would decide before the landing page is known. Every web
 * sign-in path ends in Login — password, Google, passkey, invite acceptance and
 * a remember-me cookie opening a new session — so none needs its own hook. The
 * API's bearer guard fires no Login, which is right: an app has no page to show
 * a card on. Found by listener discovery, since handle() type-hints the event.
 */
class QueueSignInPrompt
{
    public function handle(Login $event): void
    {
        if (! PromptInbox::enabled() || $event->guard !== 'web') {
            return;
        }

        session()->put(PromptInbox::SESSION_KEY, true);
    }
}
