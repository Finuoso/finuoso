<?php

namespace App\BudgetPlanning;

/**
 * Where one line of the next-year budget wizard takes its figure from.
 *
 * Three answers a reader picks between and one they do not: an itemized line
 * is carried with its items, because a line with items has a derived amount
 * (the auto-rollup rule) and setting a figure on it would either be undone by
 * the next item edit or have to delete the items to stick. ROADMAP's Planner
 * follow-up names this as the question "Use this figure" had to answer, and
 * this is the answer: the items come across, and the planner is where a line
 * built from items is changed.
 */
enum PlanChoice: string
{
    /** This year's budget, as written. */
    case Budget = 'budget';

    /** The Next-Year Planner's suggestion, which says which figure it is. */
    case Suggested = 'suggested';

    /** A figure the reader types. */
    case Own = 'own';

    /** Carried with its items. Never chosen; it is what an itemized line is. */
    case Items = 'items';
}
