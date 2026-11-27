<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Str;

class Invitation extends Model
{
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
            'expires_at' => now()->addDays(7),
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
