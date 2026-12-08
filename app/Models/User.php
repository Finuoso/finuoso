<?php

namespace App\Models;

// use Illuminate\Contracts\Auth\MustVerifyEmail;
use App\Notifications\ResetPasswordNotification;
use Database\Factories\UserFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Str;
use Laravel\Fortify\TwoFactorAuthenticatable;
use Laravel\Passkeys\Contracts\PasskeyUser;
use Laravel\Passkeys\PasskeyAuthenticatable;
use Laravel\Passport\Contracts\OAuthenticatable;
use Laravel\Passport\HasApiTokens;

#[Fillable(['name', 'email', 'password'])]
#[Hidden(['password', 'remember_token', 'two_factor_secret', 'two_factor_recovery_codes'])]
class User extends Authenticatable implements OAuthenticatable, PasskeyUser
{
    /** @use HasFactory<UserFactory> */
    use HasApiTokens, HasFactory, Notifiable, PasskeyAuthenticatable, TwoFactorAuthenticatable;

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
            'is_admin' => 'boolean',
            'suspended_at' => 'datetime',
            'last_sign_in_at' => 'datetime',
        ];
    }

    /**
     * An address is stored lowercase, whoever writes it. Fortify lowercases what
     * is typed at /login and on Forgot password (lowercase_usernames), and SQLite
     * compares case-sensitively, so a row stored as typed could never be found
     * by a password sign-in again. Here rather than in each writer so a new
     * writer cannot forget it, which also makes the case-sensitive unique index
     * mean what it should. The rule is in docs/user-accounts.md.
     */
    protected function email(): Attribute
    {
        return Attribute::make(set: fn (string $value) => Str::lower(trim($value)));
    }

    /**
     * Whether an operator has closed this account's doors.
     *
     * Reversible and destructive of nothing — no row is touched, and the user's
     * own export and delete are untouched too. Enforcement is in three places
     * rather than one, and the split is deliberate: App\Http\Middleware\
     * EnsureNotSuspended is the chokepoint that catches every path including the
     * passkey ceremony, which has no app-side hook at all, while the password
     * and Google paths check for themselves so the reader is told the truth
     * instead of being signed in and then thrown out.
     */
    public function isSuspended(): bool
    {
        return $this->suspended_at !== null;
    }

    public function socialIdentities(): HasMany
    {
        return $this->hasMany(SocialIdentity::class);
    }

    /**
     * Preferences, read on nearly every request (the layout needs the color mode and
     * density, the navbar needs the accounts flag). withDefault() means a user who has
     * never opened Settings costs one query and no row, and Eloquent memoizes the
     * relation so repeated reads within a request are free.
     */
    public function settings(): HasOne
    {
        return $this->hasOne(UserSetting::class)->withDefault();
    }

    /**
     * A new email address waiting to be confirmed from its own inbox, if any
     * (App\Services\EmailChanger). Read only by the Security tab.
     */
    public function emailChange(): HasOne
    {
        return $this->hasOne(EmailChange::class);
    }

    /**
     * The optional tools this user has turned on (Settings → Tools). Read through
     * enabledModuleKeys(), and through App\Modules\ModuleRegistry everywhere else,
     * since a row only counts while the operator still offers that module.
     */
    public function modules(): HasMany
    {
        return $this->hasMany(UserModule::class);
    }

    /**
     * Keys of every module row, offered or not. Memoized by the relation, so the
     * nav, three registries and a route middleware asking in one request cost one
     * query; a writer must `unsetRelation('modules')` after changing them.
     *
     * @return list<string>
     */
    public function enabledModuleKeys(): array
    {
        return $this->modules->pluck('module')->all();
    }

    /**
     * Use the queued subclass so reset mail never blocks the request.
     */
    public function sendPasswordResetNotification($token): void
    {
        $this->notify(new ResetPasswordNotification($token));
    }
}
