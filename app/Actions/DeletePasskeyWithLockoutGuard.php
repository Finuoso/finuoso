<?php

namespace App\Actions;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Validation\ValidationException;
use Laravel\Passkeys\Actions\DeletePasskey;
use Laravel\Passkeys\Passkey;

/**
 * The package's DeletePasskey with this app's lockout guard in front: never
 * remove the last way into an account. The same rule governs unlinking a social
 * identity (SocialAuthController::unlink) and setting a password.
 *
 * Bound over Laravel\Passkeys\Actions\DeletePasskey in AppServiceProvider, rather
 * than kept behind a route of our own, so there is exactly one delete endpoint
 * and it cannot be bypassed by calling the package's.
 */
class DeletePasskeyWithLockoutGuard extends DeletePasskey
{
    public function __invoke(Authenticatable $user, Passkey $passkey): void
    {
        $hasOtherWayIn = $user->password !== null
            || $user->socialIdentities()->exists()
            || $user->passkeys()->whereKeyNot($passkey->getKey())->exists();

        if (! $hasOtherWayIn) {
            // ValidationException so a form post redirects back with the message in
            // the `passkey` bag the settings page already renders, while an XHR
            // caller gets 422 JSON. Both paths reach the UI.
            throw ValidationException::withMessages([
                'passkey' => __('Set a password before removing this passkey — it is currently your only way to sign in.'),
            ]);
        }

        parent::__invoke($user, $passkey);
    }
}
