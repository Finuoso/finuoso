<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Str;

class Invitation extends Model
{
    /**
     * How long an invitation stays open. Two weeks rather than one: the invitee
     * has no account yet and nothing reminds them, so a week lapsed for anyone
     * who was away when it arrived. HoneyAccount's decoy uses it too, so a
     * fabricated invitation looks like a real one.
     */
    public const LIFETIME_DAYS = 14;

    protected $fillable = ['email', 'token', 'invited_by', 'expires_at', 'accepted_at'];

    protected function casts(): array
    {
        return [
            'expires_at' => 'datetime',
            'accepted_at' => 'datetime',
        ];
    }

    /**
     * Create an invitation and return it with the plaintext token, which is
     * never stored — only its sha256 hash is.
     *
     * @return array{0: self, 1: string}
     */
    public static function issue(string $email, ?User $inviter = null): array
    {
        $plainToken = Str::random(40);

        $invitation = static::query()->create([
            'email' => Str::lower($email),
            'token' => hash('sha256', $plainToken),
            'invited_by' => $inviter?->id,
            'expires_at' => now()->addDays(self::LIFETIME_DAYS),
        ]);

        return [$invitation, $plainToken];
    }

    public static function findValidByPlainToken(string $plainToken): ?self
    {
        return static::query()->valid()->where('token', hash('sha256', $plainToken))->first();
    }

    public function scopeValid(Builder $query): Builder
    {
        return $query->whereNull('accepted_at')->where('expires_at', '>', now());
    }

    public function inviter(): BelongsTo
    {
        return $this->belongsTo(User::class, 'invited_by');
    }

    public function status(): string
    {
        return match (true) {
            $this->accepted_at !== null => 'Accepted',
            $this->expires_at->isPast() => 'Expired',
            default => 'Pending',
        };
    }
}
