<?php

namespace App\Models;

use App\Enactment\EnactmentKind;
use App\Models\Concerns\BelongsToUser;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * One thing the reader still has to go and do outside Finuoso.
 *
 * Written by App\Services\EnactmentRecorder, inside the same transaction as the
 * apply that caused it, and read by nothing that calculates. **A tick on one of
 * these must never move a figure on any page** — see the migration docblock for
 * why that constraint is the feature rather than a limitation of it.
 *
 * `source_type`/`source_id` is morph-lite with no foreign key, so a row
 * outlives the plan that produced it: deleting the plan does not cancel the
 * phone call. Display reads `source_label`, frozen at apply time, and never
 * dereferences the id.
 */
class EnactmentItem extends Model
{
    use BelongsToUser, HasFactory;

    public const SOURCE_DEBT_PLAN = 'debt-plan';

    public const SOURCE_RETIREMENT_STRATEGY = 'retirement-strategy';

    /**
     * Finishing a savings goal, paying off a debt, or both at once.
     *
     * `source_id` is the **debt's** id, never the goal's, because this source
     * only ever writes a row when a debt is involved — a goal closing alone has
     * no counterparty and emits nothing (App\Enactment\CloseoutEnactment says
     * why). That keeps the recorder's superseding rule meaningful here: closing
     * the same debt twice replaces the open promise rather than stacking two.
     */
    public const SOURCE_CLOSEOUT = 'closeout';

    protected $fillable = [
        'source_type', 'source_id', 'source_label', 'kind', 'subject',
        'title', 'detail', 'due_on', 'sort_order', 'applied_at', 'completed_at',
    ];

    protected function casts(): array
    {
        return [
            'kind' => EnactmentKind::class,
            'due_on' => 'date',
            'applied_at' => 'datetime',
            'completed_at' => 'datetime',
        ];
    }

    /** Still to do. */
    public function scopeOpen(Builder $query): Builder
    {
        return $query->whereNull($query->qualifyColumn('completed_at'));
    }

    /** Ticked off. History, and never deleted by a re-apply. */
    public function scopeDone(Builder $query): Builder
    {
        return $query->whereNotNull($query->qualifyColumn('completed_at'));
    }

    public function isDone(): bool
    {
        return $this->completed_at !== null;
    }

    /**
     * Who the reader has to deal with. Derived rather than stored — see
     * EnactmentKind, which owns this copy so that improving it improves
     * follow-ups written months ago too.
     */
    public function whoWith(): string
    {
        return $this->kind->whoWith();
    }

    /**
     * How the batch header dates itself — "applied Sep 13, 2026".
     *
     * Derived from `source_type` rather than stored, the whoWith() reasoning:
     * improving this word improves rows written months ago. It exists because
     * *applied* is a plan's verb and a close-out is not a plan — nobody applies
     * having paid off a card. The column is still called `applied_at` on every
     * row, which is right: it is when the writes landed, whatever caused them.
     */
    public function sourceVerb(): string
    {
        return $this->source_type === self::SOURCE_CLOSEOUT ? 'recorded' : 'applied';
    }
}
