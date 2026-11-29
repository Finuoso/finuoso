<?php

namespace App\Models;

use App\Models\Concerns\BelongsToUser;
use Illuminate\Database\Eloquent\Model;

/**
 * One delivery of a sign-in prompt for one occurrence. See the migration for why
 * this row is the whole of a prompt's state, and docs/prompt-rules.md.
 */
class UserPrompt extends Model
{
    use BelongsToUser;

    /** The user followed the prompt's own link. */
    public const ANSWER_ACTED = 'acted';

    /** The user waved it away. */
    public const ANSWER_DISMISSED = 'dismissed';

    protected $fillable = ['key', 'occurrence', 'shown_at', 'shown_count', 'remind_at', 'answer', 'answered_at'];

    protected $attributes = [
        'occurrence' => '',
        'shown_count' => 0,
    ];

    protected function casts(): array
    {
        return [
            'shown_at' => 'datetime',
            'remind_at' => 'datetime',
            'answered_at' => 'datetime',
            'emailed_at' => 'datetime',
        ];
    }

    public function isAnswered(): bool
    {
        return $this->answer !== null;
    }

    public function isHeldBack(): bool
    {
        return $this->remind_at !== null && $this->remind_at->isFuture();
    }
}
