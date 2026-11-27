<?php

namespace Tests\Unit;

use App\Support\LedgerFilter;
use App\Support\LedgerFilterLadder;
use Tests\TestCase;

/**
 * The ladder is a single declaration of which *unset* fields a bar can afford to draw
 * at a given width, and the class that hides each one is derived from it rather than
 * written out per field. A mistake here can't be checked by looking at a page, because
 * it shows up only inside one band of viewport widths and looks like a page that is
 * merely a bit odd there.
 */
class LedgerFilterLadderTest extends TestCase
{
    /**
     * The drift guard. A sixth filter added to LedgerFilter with no rung and no place
     * in ALWAYS_HIDDEN would be drawn at every width by fieldClass()'s fallback —
     * reachable, but never accounted for when the bar runs out of room.
     */
    public function test_every_filter_field_sits_on_exactly_one_rung(): void
    {
        $onLadder = array_merge(
            LedgerFilterLadder::ALWAYS_HIDDEN,
            ...array_column(LedgerFilterLadder::RUNGS, 'fields'),
        );

        // A set, not a sequence: rules() is in declaration order and the ladder is in
        // the order things are cut, and those are deliberately different.
        $sorted = static function (array $fields): array {
            sort($fields);

            return $fields;
        };

        $this->assertSame(
            $sorted(array_keys(LedgerFilter::rules())),
            $sorted($onLadder),
            'every filter field belongs on the ladder, and nothing else does',
        );
        $this->assertSame($onLadder, array_values(array_unique($onLadder)), 'no field on two rungs');
    }

    public function test_a_field_is_drawn_only_at_and_above_its_own_rung(): void
    {
        $this->assertSame('d-none d-xl-block', LedgerFilterLadder::fieldClass('search'));
        $this->assertSame('d-none d-lg-block', LedgerFilterLadder::fieldClass('from'));
        $this->assertSame('d-none d-lg-block', LedgerFilterLadder::fieldClass('to'));
        $this->assertSame('d-none d-md-block', LedgerFilterLadder::fieldClass('category'));

        // Never drawn on the bar, but still rendered into it — a display:none field
        // posts, which is what stops the bar's own submit resetting the status.
        $this->assertSame('d-none', LedgerFilterLadder::fieldClass('status'));
    }

    /**
     * The bar and the button that stands in for it must **complement** each other: the
     * two were written down separately once and drifted a breakpoint apart, leaving
     * 576–767 with no bar and no button — a ledger that could not be filtered at all,
     * and only there.
     */
    public function test_the_collapsed_button_covers_exactly_the_widths_the_bar_does_not(): void
    {
        $this->assertSame('d-none d-md-flex', LedgerFilterLadder::barClass());
        $this->assertSame('d-md-none', LedgerFilterLadder::collapsedClass());
    }
}
