<?php

namespace App\Guidance;

/**
 * Where one rule stands for one user at the moment a snapshot was taken.
 *
 * The two surfaces only ever needed half of this — a nudge is either being shown
 * or it is not — but the guidance page exists to answer the other half: what the
 * app is watching, what it is holding back, and why. Keeping the states in one
 * enum is what stops that page reconstructing them from a nudge list and a pile
 * of user_nudges rows, which is a mapping that would then live in Blade.
 *
 * Showing and Dismissed both mean the rule *applies*. They differ only in whether
 * the user has already answered it, which is why the page can honestly say a
 * dismissed nudge is still true — the thing the surfaces deliberately never say.
 *
 * Waiting is the opposite claim and the reason this enum has five cases rather
 * than four: the rule's prerequisites are not met, so it has not been evaluated
 * at all. Every null out of evaluate() used to land in Quiet, which drew as
 * "All clear" — so "Plan next year's budget" read as handled for the ten months
 * of the year it cannot fire, and a two-day-old account was told "Add past years"
 * was all clear before it had ever been asked. Quiet now means only what it says.
 *
 * # A backing value was reused
 *
 * `Waiting` kept the string 'waiting' while changing meaning, and the state it
 * used to name is now `Dismissed`. That is safe only because
 * GuidanceEvaluator::CACHE_VERSION was bumped in the same commit, so no payload
 * written under the old meaning is ever read back. Do not assume these strings
 * have been stable across releases; bump the version again if one moves.
 *
 * Declaration order is display order — GuidancePageController iterates cases()
 * to build the page's sections — and runs from most to least actionable.
 * Waiting and Quiet still exist as real outcomes the cache computes (a snapshot
 * evaluates every rule, per the guidance cache rule), but the controller rejects
 * both before the page ever sees them; they carry nothing a reader can act on
 * and only grow with the registry. Keep evaluating them regardless — dropping
 * them from evaluate() rather than from the page would break the dormancy split
 * this docblock explains above.
 *
 * The class methods follow App\Enums\SavingsGoalStatus, and for its reason: no
 * Blade holds a copy of the mapping.
 */
enum RuleState: string
{
    /** Applies, and free to speak — on the banner or the Next Steps widget right now. */
    case Showing = 'showing';

    /** Applies, but the user snoozed or dismissed it and that answer still stands. */
    case Dismissed = 'dismissed';

    /** Not evaluated: its prerequisites are unmet, so it has nothing it *could* say yet. */
    case Waiting = 'waiting';

    /** Evaluated, and does not currently apply. Nothing to say, which is the good case. */
    case Quiet = 'quiet';

    /** Filtered out by GuidanceRegistry::available() — it needs the ledger, or a tool (App\Modules), that is off. */
    case Unavailable = 'unavailable';

    public function label(): string
    {
        return match ($this) {
            self::Showing => 'Showing now',
            self::Dismissed => 'Dismissed',
            self::Waiting => 'Waiting',
            self::Quiet => 'All clear',
            self::Unavailable => 'Not available',
        };
    }

    /**
     * The section's one-line explanation. It sits under the heading on the
     * guidance page, which is the only surface that draws these at all.
     */
    public function description(): string
    {
        return match ($this) {
            self::Showing => 'On your dashboard right now.',
            self::Dismissed => 'These still apply. You have asked not to be told about them yet.',
            self::Waiting => 'Not enough to go on yet. These start watching once there is.',
            self::Quiet => 'Checked, and nothing to report.',
            self::Unavailable => 'These need a part of Finuoso you have turned off — the account ledger, or a tool in Settings → Tools.',
        };
    }

    /** text-bg-* computes its own readable foreground, so these stay on the plain tokens. */
    public function badgeClass(): string
    {
        return match ($this) {
            self::Showing => 'text-bg-primary',
            self::Dismissed => 'text-bg-secondary',
            self::Waiting => 'text-bg-info',
            self::Quiet => 'text-bg-success',
            self::Unavailable => 'text-bg-light',
        };
    }

    /**
     * Whether the page ships this section's rows behind a Show/Hide disclosure.
     *
     * Only Showing stays open — it is the one section a user can act on right
     * now. Dismissed used to ship open alongside it, but that list only grows:
     * every rule a user has ever waved away sits there forever, and most visits
     * have nothing to do with it. It collapses behind the same
     * `.collapse-toggle` Waiting and All clear used before they were dropped
     * from the page outright (see GuidancePageController) — this is that
     * control's one remaining use.
     */
    public function collapsedByDefault(): bool
    {
        return match ($this) {
            self::Showing => false,
            default => true,
        };
    }
}
