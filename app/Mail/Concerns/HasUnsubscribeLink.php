<?php

namespace App\Mail\Concerns;

use Illuminate\Mail\Mailables\Headers;

/**
 * For a mailable whose recipient can stop it (App\Enums\EmailList). The class
 * takes the finished link as `$unsubscribeUrl`, a string rather than the user,
 * so a queued copy says what was true when it was composed. Its template prints
 * the link with the mail opt-out component; this adds the RFC 8058 headers that
 * give the reader's mail client its own Unsubscribe button, which posts to the
 * same link.
 */
trait HasUnsubscribeLink
{
    public function headers(): Headers
    {
        return new Headers(text: [
            'List-Unsubscribe' => "<{$this->unsubscribeUrl}>",
            'List-Unsubscribe-Post' => 'List-Unsubscribe=One-Click',
        ]);
    }
}
