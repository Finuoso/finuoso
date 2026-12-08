<?php

namespace App\Models;

use App\Models\Concerns\BelongsToUser;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

/**
 * A new email address waiting to be confirmed from its own inbox. Written and
 * consumed only by App\Services\EmailChanger; see the email-change rule in
 * docs/user-accounts.md. The token is stored as its sha256 (the Invitation
 * shape), so a read of this table cannot complete anybody's change.
 */
class EmailChange extends Model
{
    use BelongsToUser;

    /** How long the emailed link works. */
    public const LIFETIME_HOURS = 24;

    protected $fillable = ['email', 'token', 'expires_at'];

    protected function casts(): array
    {
        return [
            'expires_at' => 'datetime',
        ];
    }

    /**
     * Replace the user's pending change with one for `$email`, returning it
     * with the plaintext token, which is never stored.
     *
     * @return array{0: self, 1: string}
     */
    public static function issue(User $user, string $email): array
    {
        $plainToken = Str::random(40);

        static::query()->where('user_id', $user->id)->delete();

        $change = new static([
            'email' => $email,
            'token' => hash('sha256', $plainToken),
            'expires_at' => now()->addHours(self::LIFETIME_HOURS),
        ]);
        $change->forceFill(['user_id' => $user->id])->save();

        return [$change, $plainToken];
    }

    public static function findValidByPlainToken(string $plainToken): ?self
    {
        return static::query()->valid()->where('token', hash('sha256', $plainToken))->first();
    }

    public function scopeValid(Builder $query): Builder
    {
        return $query->where('expires_at', '>', now());
    }
}
