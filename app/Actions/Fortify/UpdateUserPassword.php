<?php

namespace App\Actions\Fortify;

use App\Models\User;
use App\Enums\RevocationReason;
use App\Services\SessionRevoker;
use App\Support\RecentAuthentication;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use Laravel\Fortify\Contracts\UpdatesUserPasswords;

class UpdateUserPassword implements UpdatesUserPasswords
{
    use PasswordValidationRules;

    /**
     * Validate and update the user's password.
     *
     * Accounts created via Google or a passkey start with a null password;
     * for them this action *sets* the first password, so there is no
     * current password to demand.
     *
     * @param  array<string, string>  $input
     *
     * @throws ValidationException
     */
    public function update(User $user, array $input): void
    {
        $rules = ['password' => $this->passwordRules()];

        if ($user->password !== null) {
            $rules['current_password'] = ['required', 'string', 'current_password:web'];
        } elseif (! RecentAuthentication::isRecent()) {
            // Setting the *first* password on a passwordless (Google/passkey) account
            // grants permanent credentialed access, so a stolen idle session must not
            // be able to plant one silently. Require a fresh strong factor — signing
            // in again with the existing method refreshes this window. Passkey
            // enrollment is guarded by the same rule (RequiresRecentAuthentication).
            throw ValidationException::withMessages([
                'password' => __('Please sign in again before setting a password.'),
            ])->errorBag('updatePassword');
        }

        Validator::make($input, $rules, [
            'current_password.current_password' => __('The provided password does not match your current password.'),
        ])->validateWithBag('updatePassword');

        $user->forceFill([
            'password' => Hash::make($input['password']),
        ])->save();

        // A new password is most often a response to a suspected compromise, so
        // it ends every other session, remember-me cookie and connected app, and
        // keeps the one making the change (the Security page says so beside the
        // form). The same act as "Sign out other sessions", SessionRevoker.
        app(SessionRevoker::class)->revoke($user, RevocationReason::PasswordChange, request()->hasSession() ? request()->session()->getId() : null);
    }
}
