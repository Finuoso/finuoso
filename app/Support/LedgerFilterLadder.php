<?php

namespace App\Support;

/**
 * The order in which the ledger's filter controls leave the bar as it narrows.
 *
 * The bar used to be all-or-nothing: five controls at ≥xl and a single button below
 * it, which threw away the 700-odd pixels a tablet actually has. It sheds one control
 * per breakpoint instead — the ledger column ladder's own idea, cheapest-per-pixel
 * first, so every tier fits without wrapping and each keeps as much as it can afford.
 *
 * Cutting a control here is **not** cutting a filter. The fields are hidden with
 * `d-none`, and a display:none field still posts, so a filter whose control has left
 * the bar keeps its value and round-trips when Filter is pressed. Never "optimize"
 * that by rendering only the visible fields: the ones off screen would silently reset
 * on the next submit. Every filter also stays editable at every width through
 * #ledgerFilterModal, which renders the whole set unconditionally.
 *
 * Status is off the bar at *every* width — see ALWAYS_HIDDEN. The rest go in this
 * order, and the order is a judgment about what a *bar* is for rather than a ranking
 * of the filters themselves:
 *   1. Search       — first. It is the one field you arrive at meaning to type a
 *      sentence into, which is what a dialog is good at and a 128px box wedged between
 *      two date pickers is not. Cutting it first is also what pays for the toolbar's
 *      Import/Export staying inline a tier longer than they otherwise could: it is the
 *      widest single control on the bar, and the actions need about that much.
 *   2. The date range — two fields, ~230px, the most expensive thing left for one
 *      filter, and two bare native date pickers are the wrong narrow-screen control
 *      anyway (ROADMAP wants a preset select instead).
 *   3. Category      — last on the bar: "the one that turns the ledger into an answer",
 *      and the cheapest of the three to keep.
 *
 * Declared once so the class that hides each field and the class that draws the
 * collapsed button in its place can never drift apart — see barClass()/collapsedClass().
 *
 * A field that is *active* is a separate question from what this class answers: it
 * drops off the bar at every width, not just a narrow one, and shows as a clearable
 * chip instead (App\Support\LedgerFilter::chips()). This ladder only ever decides
 * which *unset* fields a given width can still afford to draw.
 */
final class LedgerFilterLadder
{
    /**
     * Fields the bar never draws, whatever the width — the rung above the first rung.
     *
     * Status is here because it is a *mode*, not a term: a reader sets it rarely and
     * leaves it, so a control for it earns none of the ~130px it costs on the one row
     * in the app with no room. It is also why the bar always carries a way into
     * #ledgerFilterModal, at every width including the widest — with something
     * permanently behind the modal there is no width at which that button is dead
     * weight, which is what let it lose its breakpoint.
     *
     * @var list<string>
     */
    public const ALWAYS_HIDDEN = ['status', 'review'];

    /**
     * Rungs from first-cut to last-cut. `above` is the breakpoint at and above which
     * that rung's fields are still drawn on the bar.
     *
     * @var list<array{above: string, fields: list<string>}>
     */
    public const RUNGS = [
        ['above' => 'xl', 'fields' => ['search']],
        ['above' => 'lg', 'fields' => ['from', 'to']],
        ['above' => 'md', 'fields' => ['category']],
    ];

    /**
     * The utility classes that draw one field only at and above its own rung.
     *
     * An always-hidden field still gets a wrapper and is still rendered into the bar's
     * form — `d-none`, so it never draws, but a display:none field still posts, which is
     * what keeps it from being reset by a submit from the bar. Never leave it out of the
     * markup instead.
     */
    public static function fieldClass(string $field): string
    {
        if (in_array($field, self::ALWAYS_HIDDEN, true)) {
            return 'd-none';
        }

        foreach (self::RUNGS as $rung) {
            if (in_array($field, $rung['fields'], true)) {
                return 'd-none d-'.$rung['above'].'-block';
            }
        }

        // A field nobody put on the ladder is always drawn rather than never — the
        // safe direction, since the alternative is a control that exists in the
        // markup and can be reached at no width at all.
        return '';
    }

    /**
     * The bar itself, drawn while at least one of its fields still is. Below the last
     * rung it holds nothing but its own buttons, which the collapsed cluster already
     * carries.
     */
    public static function barClass(): string
    {
        return 'd-none d-'.self::lastRung().'-flex';
    }

    /**
     * The exact complement of barClass(), for the controls that stand in for the bar
     * once it is gone — the button that opens the modal, and its Clear.
     *
     * Derived rather than written down because the two were written down once, as
     * `d-sm-none` against a bar that had since moved up to `d-md-flex`, and the result
     * was a 190px band of widths with no bar *and* no button: a page you could not
     * filter at all, visible only between 576 and 767 and nowhere else.
     */
    public static function collapsedClass(): string
    {
        return 'd-'.self::lastRung().'-none';
    }

    /** The breakpoint the last field on the bar leaves at — where the bar itself ends. */
    private static function lastRung(): string
    {
        return self::RUNGS[array_key_last(self::RUNGS)]['above'];
    }
}
