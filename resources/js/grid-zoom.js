// The browser half of <x-grid-zoom>; the before-paint half is the inline script in that
// component, and the two have to agree on the key and the clamp the way theme-boot and
// theme.js do.
//
// One level for every grid and every page. The four differ wildly in natural width
// (thirteen columns, nineteen, forty-odd, fourteen), but they are read on one screen,
// and a per-grid memory would mean the worksheet and the report disagreeing about how
// big text is on the same device. Fit is per page and settles the difference in one tap.

const KEY = 'finuoso-grid-zoom';
const PROP = '--grid-zoom';

// 50 is the floor for a reason: at 50% a .table-sm input is ~15px tall, well under the
// 24px minimum touch target, and its type renders at 8px. Below this the grid is neither
// readable nor tappable. 80% is the last comfortable *editing* level (~25px targets) —
// left as a fact in the docs rather than enforced here, because the budget report is
// read-only and belongs at the low end.
const STEPS = [50, 60, 70, 80, 90, 100];

// A couple of pixels of slack before calling a table "overflowing". Sub-pixel column
// widths routinely leave scrollWidth a hair over clientWidth on a table that visibly
// fits, and the control blinking in and out across that boundary is worse than either
// answer.
const FIT_SLACK = 2;

const snapDown = (value) => STEPS.filter((step) => step <= value).pop() ?? STEPS[0];

function storedLevel() {
    const level = Number(localStorage.getItem(KEY));
    return STEPS.includes(level) ? level : 100;
}

let grid = null;
let controls = [];

// `persist` is false for every level this module decides on its own. A screen wide
// enough not to need the control must not overwrite the level the user chose on a
// screen that did — the stored value belongs to the narrow case, and the wide case is
// only ever borrowing 100%.
function apply(level, { persist = false } = {}) {
    document.documentElement.style.setProperty(PROP, level / 100);
    if (persist) localStorage.setItem(KEY, String(level));

    for (const control of controls) {
        control.querySelector('[data-grid-zoom-fit]').textContent = `${level}%`;
        control.querySelector('[data-grid-zoom-step="-10"]').disabled = level <= STEPS[0];
        control.querySelector('[data-grid-zoom-step="10"]').disabled = level >= STEPS.at(-1);
    }
}

// Always measured at 100%, never at the level currently applied. Both clientWidth and
// scrollWidth are reported in the element's own (zoomed) pixels, so their ratio divides
// the level out for free — but only while the table still overflows. Once it fits,
// scrollWidth collapses to clientWidth and the ratio answers 1 at any level, which is
// how a Fit pressed at 50% would say "you already fit" instead of zooming back in, and
// how a page loaded at 50% on a wide screen would decide it never needed the control.
function overflowAtFullSize() {
    apply(100);
    return { client: grid.clientWidth, scroll: grid.scrollWidth };
}

// Whether the control is offered at all is a measurement, not a breakpoint. The three
// grids cross the "fits on this screen" line at wildly different widths — the worksheet
// at ~1300px, the report at ~1850, the needs analysis at a horizon it never reaches —
// so one media query could only ever be right for one of them, and would be wrong again
// the moment a category name got longer.
function evaluate() {
    const { client, scroll } = overflowAtFullSize();
    const needed = scroll > client + FIT_SLACK;

    for (const control of controls) {
        control.hidden = !needed;
    }

    if (needed) apply(storedLevel());
}

function fit() {
    const { client, scroll } = overflowAtFullSize();
    apply(snapDown((client / scroll) * 100), { persist: true });
}

export function initGridZoom() {
    grid = document.querySelector('.zoomable-grid');
    if (grid === null) return;

    controls = [...document.querySelectorAll('[data-grid-zoom]')];

    // Firefox only standardized zoom in 126. Without it the grids simply scroll the way
    // they always did, which is a working page — so the control stays hidden rather than
    // shipping a button that does nothing.
    if (controls.length === 0 || !window.CSS?.supports('zoom', '0.5')) return;

    evaluate();

    // Observed on the scroller's *parent*, which is never zoomed. Observing the grid
    // itself would loop: applying a level changes its own local width, which fires the
    // observer, which re-applies. The parent's box only moves when the layout does —
    // a rotation, a browser zoom, a wrapped toolbar — which is exactly when the answer
    // to "does this still fit" can change.
    new ResizeObserver(evaluate).observe(grid.parentElement);

    // Delegated from document, the modal-form idiom: one listener whatever the page is
    // and however many controls it renders.
    document.addEventListener('click', (event) => {
        const step = event.target.closest('[data-grid-zoom-step]');
        if (step) {
            const next = storedLevel() + Number(step.dataset.gridZoomStep);
            apply(Math.min(STEPS.at(-1), Math.max(STEPS[0], next)), { persist: true });
            return;
        }

        if (event.target.closest('[data-grid-zoom-fit]')) fit();
    });
}
