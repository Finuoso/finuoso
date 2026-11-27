<?php

namespace App\Models\Concerns;

use App\Models\User;
use App\Support\CurrentUser;
use App\Support\RowQuota;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

trait BelongsToUser
{
    /**
     * `user_id` is deliberately **not** in any model's `$fillable`, so a
     * `Model::create($request->all())` cannot let a caller choose whose row it
     * writes. That closes the mass-assignment hole, but it also means the column
     * now has exactly two ways to be set: this hook, or an explicit `forceFill`
     * in a writer that knows the owner is somebody other than whoever is signed
     * in — the invite-time category installer and the social-identity writer
     *
     * Which makes a *null* owner the failure to worry about — and it is already
     * loud, which is worth stating so nobody adds a second guard here that can
     * never fire. `CurrentUser::id()` throws `AuthenticationException` rather
     * than answering null, so this line either sets a real owner or raises; the
     * column is never silently left empty. A console command that means to write
     * for somebody calls `Auth::setUser()` first, as console commands do.
     */
    public static function bootBelongsToUser(): void
    {
        static::creating(function ($model) {
            $model->user_id ??= CurrentUser::id();

            // The row-quota rule. Here rather than in each writer so a model
            // added later is covered without anyone remembering to ask.
            $quota = app(RowQuota::class);
            $quota->ensureRoom(static::class, $model->user_id);
            $quota->record(static::class, $model->user_id);
        });
    }

    /**
     * Every row this user owns, for RowQuota to count. Without global scopes,
     * so a closed goal or a finished debt still counts toward the ceiling — it
     * is still a row on the disk.
     */
    public static function quotaQuery(int $userId): Builder
    {
        return static::query()->withoutGlobalScopes()->where('user_id', $userId);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function scopeForUser(Builder $query): Builder
    {
        return $query->where($query->qualifyColumn('user_id'), CurrentUser::id());
    }

    /**
     * Scope route-model binding to the current user, so a guessed id for another
     * user's record resolves to a 404 by construction. Controllers still assert
     * ownership explicitly as defense-in-depth, but this makes the safe path the
     * default rather than something every new endpoint must remember. All routes
     * binding these models sit inside the `auth` group, so a user is always
     * present when this runs.
     */
    public function resolveRouteBinding($value, $field = null)
    {
        return $this->forUser()
            ->where($field ?? $this->getRouteKeyName(), $value)
            ->first();
    }
}
