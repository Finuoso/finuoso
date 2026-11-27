<?php

namespace App\Models;

use App\Enums\MilestoneAnchor;
use App\Models\Concerns\BelongsToUser;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One dated change to a retirement trajectory.
 *
 * `params` is opaque JSON whose shape is decided by `type` and read only by the
 * matching App\Retirement\Milestones handler. Nothing else in the app looks
 * inside it, which is what lets a new milestone kind ship without a migration —
 * the same invariant DebtPlanAction states.
 *
 * `strategy_id` null means this belongs to the *situation*: a fact about the
 * person, inherited by every course including the current one. Non-null means a
 * proposal on that strategy alone. See the migration's docblock and the
 * milestone rule in docs/retirement-rules.md.
 */
class RetirementMilestone extends Model
{
    use BelongsToUser, HasFactory;

    protected $fillable = [
        'strategy_id', 'type', 'anchor', 'anchor_offset', 'sort_order', 'params', 'note',
    ];

    protected function casts(): array
    {
        return [
            'anchor' => MilestoneAnchor::class,
            'anchor_offset' => 'integer',
            'sort_order' => 'integer',
            'params' => 'array',
        ];
    }

    public function strategy(): BelongsTo
    {
        return $this->belongsTo(RetirementStrategy::class, 'strategy_id');
    }

    /** True when this milestone is a fact on the situation rather than a strategy's proposal. */
    public function isSituational(): bool
    {
        return $this->strategy_id === null;
    }

    /**
     * The when-clause, rendered from the row rather than from the handler.
     *
     * A handler describes only *what* changes — it never sees the anchor — so
     * this is the one place the timing is put into words and the two halves
     * cannot drift apart.
     */
    public function whenLabel(): string
    {
        return $this->anchor->describe((int) $this->anchor_offset, capitalize: true);
    }
}
