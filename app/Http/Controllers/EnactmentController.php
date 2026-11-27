<?php

namespace App\Http\Controllers;

use App\Models\EnactmentItem;
use Illuminate\Contracts\View\View;

/**
 * Follow-ups: everything the reader still has to do outside Finuoso, across
 * both the debt advisor and the retirement planner.
 *
 * A page of its own rather than a card on the two tabs that produce these,
 * for three reasons. The list has to survive days, which a post-apply flash
 * cannot. It is one list — "change your payroll deduction" is not something
 * anybody visits the Strategies tab to remember, and splitting it in two by
 * where it came from serves the app's structure rather than the reader's. And
 * printing wants a page: the global `@media print` block already strips the
 * chrome off any page, so a dedicated one prints clean, where printing the
 * Plans tab would bring every plan card along with it.
 *
 * Not folded into /guidance either. The guidance page rule makes that strictly
 * a view over the rule registry grouped by RuleState, and an item is a
 * different grain — per action rather than per user per rule.
 */
class EnactmentController extends Controller
{
    public function index(): View
    {
        $items = EnactmentItem::forUser()
            ->orderBy('applied_at')
            ->orderBy('sort_order')
            ->orderBy('id')
            ->get();

        return view('enactment.index', [
            // Grouped by the apply that produced them: a batch is one promise,
            // made on one date, and reading it back that way is what lets the
            // heading say which plan asked for it.
            'batches' => $items->whereNull('completed_at')
                ->groupBy(fn (EnactmentItem $i) => $i->source_type.':'.$i->source_id.':'.$i->applied_at->timestamp)
                ->values(),
            // Done rows are history and only grow, so they ship collapsed —
            // the treatment the guidance page's Dismissed section already gets.
            'done' => $items->whereNotNull('completed_at')->sortByDesc('completed_at')->values(),
        ]);
    }
}
