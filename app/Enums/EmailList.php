<?php

namespace App\Enums;

use App\Models\User;
use Illuminate\Support\Facades\URL;

/**
 * The emails a user can stop, each backed by its own `user_settings` column.
 *
 * Every one carries a link that turns off itself and nothing else
 * (App\Http\Controllers\EmailUnsubscribeController, the unsubscribe rule in
 * docs/architecture.md). Adding a list means a case here, a column, and the
 * mailable taking `unsubscribeUrl()`.
 */
enum EmailList: string
{
    case Release = 'release';
    case Digest = 'digest';
    case Bank = 'bank';

    /** The `user_settings` column that is this list's opt-out. */
    public function column(): string
    {
        return match ($this) {
            self::Release => 'release_emails',
            self::Digest => 'digest_emails',
            self::Bank => 'bank_emails',
        };
    }

    /** What the unsubscribe page calls these emails, in the middle of a sentence. */
    public function noun(): string
    {
        return match ($this) {
            self::Release => 'release notes',
            self::Digest => 'the weekly digest',
            self::Bank => 'bank connection alerts',
        };
    }

    /**
     * A link that never expires, because an email is read whenever it is read.
     *
     * Signed as a *relative* path and made absolute afterwards. The check then
     * compares paths alone, so a proxy that reaches the app as plain http (a
     * `TRUSTED_PROXIES` that is wrong) cannot fail a link that was signed as https.
     */
    public function unsubscribeUrl(User $user): string
    {
        return url(URL::signedRoute('email.unsubscribe', ['user' => $user->getKey(), 'list' => $this->value], absolute: false));
    }
}
