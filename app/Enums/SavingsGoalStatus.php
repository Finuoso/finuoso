<?php

namespace App\Enums;

/**
 * What a savings goal is doing, in the one place the savings page and the two
 * dashboard widgets read it from. Three states, and the third is what makes the
 * other two honest:
 *
 * FullyFunded replaces the old "On track forever past 100%" — a finished goal is
 * not a goal still going well. OnTrack is the time comparison: funded share
 * against elapsed share of the savings window. Behind is everything else.
 *
 * An **ongoing** goal (no target date) is never OnTrack. It has no window, so
 * there is no trend to be on the right side of: it is FullyFunded or it is
 * Behind, and Behind there means "not there yet" rather than "falling short".
 *
 * The four class methods exist so no Blade holds a copy of the mapping — the
 * `isOnTrack() ? 'On track' : 'Behind'` ternary was pasted across four surfaces
 * and the goal spotlight's own "Goal fully funded" branch already contradicted
 * the badge it rendered directly above.
 */
enum SavingsGoalStatus: string
{
    case FullyFunded = 'fully_funded';
    case OnTrack = 'on_track';
    case Behind = 'behind';

    public function label(): string
    {
        return match ($this) {
            self::FullyFunded => 'Fully funded',
            self::OnTrack => 'On track',
            self::Behind => 'Behind',
        };
    }

    /**
     * The card badge. text-bg-* computes its own readable foreground, so these
     * stay on the plain tokens where textClass() cannot.
     *
     * FullyFunded and OnTrack share green deliberately, and the label carries
     * the difference: teal is reserved for "past the target" in the progress
     * bar, so one color keeps one meaning. A teal badge would sit over a solid
     * green bar at 100% and over a green-and-teal one at 127% — the same color
     * saying two things a pixel apart.
     */
    public function badgeClass(): string
    {
        return $this === self::Behind ? 'text-bg-warning' : 'text-bg-success';
    }

    /**
     * The same states as *type*, which is a different problem: plain
     * .text-warning is #ffc107, which the Budget Remaining rule already
     * documents as unreadable on a light surface. Only success is legible
     * unqualified.
     */
    public function textClass(): string
    {
        return $this === self::Behind ? 'text-warning-emphasis' : 'text-success';
    }

    /**
     * The funded segment's fill. The bar reports *funding*, so a finished
     * goal's bar is as green as a healthy one's.
     */
    public function barClass(): string
    {
        return $this === self::Behind ? 'bg-warning' : 'bg-success';
    }
}
