<?php

namespace App\Actions\Fortify;

use App\Enums\RevocationReason;
use App\Models\User;
use App\Services\SessionRevoker;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use Laravel\Fortify\Contracts\ResetsUserPasswords;

class ResetUserPassword implements ResetsUserPasswords
{
    use PasswordValidationRules;

    /**
     * Validate and reset the user's forgotten password.
     *
     * @param  array<string, string>  $input
     *
     * @throws ValidationException
     */
    public function reset(User $user, array $input): void
    {
        Validator::make($input, [
            'password' => $this->passwordRules(),
        ])->validate();

        $user->forceFill([
            'password' => Hash::make($input['password']),
        ])->save();

        // A reset is how an owner takes back an account someone else is in, so
        // it ends every session, remember-me cookie and connected app. The
        // reader is a guest proving their mailbox: there is no session to keep.
        app(SessionRevoker::class)->revoke($user, RevocationReason::PasswordReset);
    }
}
