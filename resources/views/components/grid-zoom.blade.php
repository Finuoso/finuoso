{{--
    The zoom control for the wide grids — the tracking worksheet, the budget report, the
    life-insurance needs analysis and the tracking import preview.

    It renders *above* its grid on every page that has one, which is what lets the @once
    script below run before the table is parsed: the stored level is in effect at first
    paint and nothing repaints at a second size. Same reason partials/theme-boot exists.

    The level is per *device*, not per user — the one deliberate exception to the color
    mode rule. A zoom level is a measurement of the screen in front of you, and carrying
    60% from a phone in landscape onto a 27-inch monitor would be a bug, not portability.
    Hence localStorage, and hence no route to save it.

    Steps, not a slider or a select: a slider reflows a forty-column grid on every pixel
    of drag, and a <select> on a phone spends a native picker on one notch. Fit is the
    one-tap answer to "show me the whole year", and it snaps *down* to a step so the
    readout never quotes a level the buttons cannot return to.

    Hidden until the script reveals it, and it only reveals it on a screen the grid does
    not already fit — that is a measurement, not a breakpoint, because the four grids
    cross the line at wildly different widths (the worksheet ~1300px, the report ~1850,
    the needs analysis never). Without JS, or in a browser without CSS zoom, the control
    stays hidden and the grids scroll the way they always did.
--}}
<div {{ $attributes->class('btn-group btn-group-sm') }} role="group" aria-label="Grid zoom" data-grid-zoom hidden>
    <button type="button" class="btn btn-outline-secondary" data-grid-zoom-step="-10"
            title="Zoom out" aria-label="Zoom out">&minus;</button>
    <button type="button" class="btn btn-outline-secondary font-monospace" data-grid-zoom-fit
            title="Fit the whole grid on screen">100%</button>
    <button type="button" class="btn btn-outline-secondary" data-grid-zoom-step="10"
            title="Zoom in" aria-label="Zoom in">+</button>
</div>

@once
    {{-- Before-paint half, the partials/theme-boot pattern: the bundle arrives too late
         to stop a grid painting at 100% and then jumping. Setting a custom property on
         <html> rather than on the scroller means this needs no DOM but the root, so it
         can run here, above the table, instead of waiting for DOMContentLoaded. Keep the
         key and the clamp in step with resources/js/grid-zoom.js — this script cannot
         import it, which is the whole reason the two are duplicated.

         It cannot know whether *this* grid on *this* screen needs the level, because the
         table is not parsed yet — so a level stored on a phone briefly applies to a
         desktop before the module measures and snaps back to 100%. That way round is the
         right one: the phone is the common case and gets no flash, and the mismatch is
         one frame on a screen where the grid was legible either way. --}}
    <script @cspNonce>
        (function () {
            const stored = Number(localStorage.getItem('finuoso-grid-zoom'));
            if (stored >= 50 && stored < 100) {
                document.documentElement.style.setProperty('--grid-zoom', stored / 100);
            }
        })();
    </script>
@endonce
