<?php

namespace App\Http\Controllers\Concerns;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * The write behind a dragged list: `{ids: [...]}`, each row's position becoming its
 * `sort_order`. The browser half is resources/js/reorder-list.js; see the list
 * order rule in docs/frontend-rules.md.
 */
trait SavesListOrder
{
    /**
     * The ids must be exactly the rows of `$list`, once each. Anything else is a
     * page out of date with the list, or somebody else's id, and is refused rather
     * than honoured in part.
     *
     * `$unlisted` is for a page that does not draw every row of the list: those
     * keep the order they had among themselves and follow the ones it does draw.
     *
     * Written through the base query on purpose. Moving a row is not an edit of it,
     * and `updated_at` is what several nudges read as "when was this last touched".
     */
    protected function saveListOrder(Request $request, Builder $list, string $stale, ?Builder $unlisted = null): JsonResponse
    {
        $validated = $request->validate([
            'ids' => ['required', 'array'],
            'ids.*' => ['integer', 'distinct'],
        ]);

        $ids = array_map('intval', $validated['ids']);
        $listed = $list->pluck('id')->all();

        if (count($ids) !== count($listed) || array_diff($ids, $listed) !== []) {
            throw ValidationException::withMessages(['ids' => $stale]);
        }

        $rest = $unlisted?->whereKeyNot($ids)->pluck('id')->all() ?? [];
        $model = $list->getModel();

        DB::transaction(function () use ($model, $ids, $rest) {
            foreach ([...$ids, ...$rest] as $position => $id) {
                $model->newQuery()->whereKey($id)->toBase()->update(['sort_order' => $position]);
            }
        });

        return response()->json(['ids' => $ids]);
    }
}
