<?php

namespace App\Http\Controllers;

use App\Models\EnactmentItem;
use App\Support\CurrentUser;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Ticking a follow-up off, and removing one that was never the reader's to do.
 *
 * The ledger's cleared toggle is the shape and the precedent, in mechanism and
 * in meaning: a box the user ticks to say the world did something, which
 * nothing simulates from. **A tick here moves no figure on any page** — see the
 * enactment_items migration for why that is the feature rather than a gap.
 *
 * Unticking has to work. A mis-tick is a lie in the other direction, and a
 * one-way control would leave the reader no way to correct it.
 */
class EnactmentItemController extends Controller
{
    public function update(Request $request, EnactmentItem $item): JsonResponse
    {
        $this->authorizeItem($item);

        $done = $request->validate(['done' => ['required', 'boolean']])['done'];

        $item->forceFill(['completed_at' => $done ? now() : null])->save();

        return response()->json(['done' => $item->isDone()]);
    }

    /**
     * "I already had that rate" — a follow-up the reader is telling us was
     * never theirs to do. It is their own note rather than domain data, so it
     * goes without a confirm modal; nothing else in the app depends on it.
     */
    public function destroy(EnactmentItem $item): JsonResponse
    {
        $this->authorizeItem($item);

        $item->delete();

        return response()->json(['deleted' => true]);
    }

    /**
     * Route binding is already scoped to the current user by BelongsToUser, so
     * this can only fire if that changes. Asserted anyway, as that trait's own
     * docblock asks — defense in depth on the one table whose rows are a record
     * of what somebody promised to do.
     */
    private function authorizeItem(EnactmentItem $item): void
    {
        abort_unless($item->user_id === CurrentUser::id(), 404);
    }
}
