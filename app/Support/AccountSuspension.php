<?php

namespace App\Support;

use Illuminate\Support\Arr;

/**
 * What a suspended account is told, in one place.
 *
 * Three callers need this sentence and two of them are in different providers:
 * the Fortify password path, the Socialite path, and the middleware that
 * catches everything else including the passkey ceremony. Three copies would be
 * three chances to say something subtly different about the same state, to the
 * one reader least able to ask why.
 *
 * It names no reason. The operator's reason lives in the auth log, and there is
 * no column for one — a reason shown here would be inviting a reply through a
 * channel this app does not have. The support address is appended only when the
 * deployment has configured one, the convention every operator-shaped setting
 * here follows, so an unconfigured instance says nothing rather than pointing at
 * a dead link.
 */
class AccountSuspension
{
    public static function message(): string
    {
        $message = __('This account has been suspended and cannot be signed in to.');

        $support = collect(config('finuoso.about.links', []))
            ->first(fn ($link) => Arr::get($link, 'label') === 'Support' && Arr::get($link, 'url'));

        return $support === null
            ? $message
            : $message.' '.__('You can reach the operator at :url.', ['url' => $support['url']]);
    }
}
