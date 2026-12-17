<?php

namespace Tests\Support;

use App\Contracts\AccountAccess;
use App\Models\User;
use App\Support\AccessLevel;

/**
 * An AccountAccess that makes accounts read-only, as a billing package would
 * for a lapsed subscription. Every account by default; only the named ones
 * when `only` is given, so a test can hold one account read-only beside one
 * that is not.
 */
final class ReadOnlyAccess implements AccountAccess
{
    public const MESSAGE = 'This account is read-only.';

    /** @param  list<int>|null  $only  user ids to hold read-only; every user when null */
    public function __construct(private readonly ?array $only = null) {}

    public function levelFor(User $user): AccessLevel
    {
        if ($this->only !== null && ! in_array($user->id, $this->only, true)) {
            return AccessLevel::full();
        }

        return AccessLevel::readOnly(self::MESSAGE);
    }
}
