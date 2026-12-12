<?php

namespace App\Support;

/**
 * The one home of the password length rule. Password::defaults() in
 * AppServiceProvider, the `minlength` and hint on every new-password form
 * (partials/password-rule), and finuoso:set-password all read it, so what a
 * form says and what the validator refuses cannot drift apart.
 *
 * A class rather than a constant on PasswordValidationRules, which is a
 * trait: PHP refuses to read a trait's constant through the trait's name.
 */
final class PasswordPolicy
{
    public const MIN_LENGTH = 8;
}
