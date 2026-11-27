// Below the navbar's expand breakpoint the dropdowns are flattened into always-open
// indented sections — see the media-breakpoint-down(md) block in app.scss, which is
// where the *look* of that lives. This file owns the half CSS cannot express: the
// toggles have to stop being controls, not merely stop looking like them.
//
// Leaving the wiring in place would be a quiet accessibility lie. With .dropdown-menu
// forced to display:block, Bootstrap's dropdown JS still toggles .show and flips
// aria-expanded on tap — nothing moves on screen, but a screen reader is told a
// collapsed menu just opened, and the toggle keeps announcing itself as a button that
// does something. So the attributes come off below the breakpoint and go back on above
// it, which also means a resize or a rotation across 768px lands in a correct state
// rather than whichever one the page happened to load in.

// Matches $grid-breakpoints md, i.e. the .navbar-expand-md on the nav partial. If that
// class ever moves to another breakpoint, this and the SCSS block have to move with it.
const EXPANDED = '(min-width: 768px)';

export function initNav() {
    const toggles = document.querySelectorAll('.navbar-nav .dropdown-toggle');

    if (!toggles.length) {
        return;
    }

    const expanded = window.matchMedia(EXPANDED);

    const apply = () => {
        for (const toggle of toggles) {
            if (expanded.matches) {
                toggle.setAttribute('data-bs-toggle', 'dropdown');
                toggle.setAttribute('aria-expanded', 'false');
                toggle.removeAttribute('tabindex');
                continue;
            }

            // Shrinking the window with a menu open would otherwise leave .show behind
            // on a menu that is now permanently visible anyway — harmless to look at,
            // but it also leaves Bootstrap's document-level dismiss listener armed.
            window.bootstrap?.Dropdown.getInstance(toggle)?.hide();

            toggle.removeAttribute('data-bs-toggle');
            toggle.removeAttribute('aria-expanded');
            toggle.setAttribute('tabindex', '-1');
        }
    };

    apply();
    expanded.addEventListener('change', apply);
}
