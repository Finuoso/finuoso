<?php

namespace App\Models;

use App\Models\Concerns\BelongsToUser;
use App\Support\UserClock;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * One user's standing answer to one guidance rule.
 *
 * `updated_at` is load-bearing for a row in a *dismissed* or *done* state: it is
 * when that answer was given, and App\Guidance\Cadence measures the answer's
 * expiry from it. That holds because GuidanceEvaluator only ever writes to a row
 * it is about to show, and showing one puts it back to `open` — so nothing
 * touches a suppressed row until the user or the cadence releases it.
 */
class UserNudge extends Model
{
    use BelongsToUser, HasFactory;

    public const STATE_OPEN = 'open';

    public const STATE_DISMISSED = 'dismissed';

    public const STATE_DONE = 'done';

    protected $fillable = ['key', 'state', 'snoozed_until', 'last_shown_at', 'shown_count', 'context'];

    protected $attributes = [
        'state' => self::STATE_OPEN,
        'shown_count' => 0,
    ];

    protected function casts(): array
    {
        return [
            'snoozed_until' => 'date',
            'last_shown_at' => 'datetime',
            'emailed_at' => 'datetime',
            'context' => 'array',
        ];
    }

    /**
     * A snooze runs out *on* its date rather than after it: "remind me in 30
     * days" means the thirtieth day, not the thirty-first.
     */
    public function isSnoozed(): bool
    {
        return $this->snoozed_until !== null && $this->snoozed_until->greaterThan(UserClock::today());
    }

    /**
     * Whether the user has answered this one. Whether that answer still stands is
     * the rule's cadence to say, measured from updated_at — see GuidanceEvaluator.
     */
    public function isAnswered(): bool
    {
        return $this->state !== self::STATE_OPEN;
    }
}
