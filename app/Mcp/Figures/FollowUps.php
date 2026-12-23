<?php

namespace App\Mcp\Figures;

use App\Models\EnactmentItem;
use App\Support\UserClock;

/**
 * The open follow-ups — what applying a debt plan, a retirement strategy or a
 * close-out left the user to do out in the world — grouped by the apply that
 * produced them, the grouping EnactmentController draws
 * (docs/enactment-rules.md). Done rows are counted rather than listed: they
 * are history, and the page ships them collapsed.
 */
class FollowUps
{
    /** @return array{batches: list<array<string, mixed>>, done_count: int} */
    public function data(): array
    {
        $items = EnactmentItem::forUser()
            ->orderBy('applied_at')
            ->orderBy('sort_order')
            ->orderBy('id')
            ->get();

        return [
            'batches' => $items->whereNull('completed_at')
                ->groupBy(fn (EnactmentItem $i) => $i->source_type.':'.$i->source_id.':'.$i->applied_at->timestamp)
                ->map(fn ($batch) => [
                    'source' => $batch->first()->source_type,
                    'source_name' => $batch->first()->source_label,
                    'date' => UserClock::day($batch->first()->applied_at)->toDateString(),
                    'verb' => $batch->first()->sourceVerb(),
                    'items' => $batch->map(fn (EnactmentItem $i) => [
                        'title' => $i->title,
                        'detail' => $i->detail,
                        'who_with' => $i->whoWith(),
                        'due_on' => $i->due_on?->toDateString(),
                    ])->values()->all(),
                ])->values()->all(),
            'done_count' => $items->whereNotNull('completed_at')->count(),
        ];
    }
}
