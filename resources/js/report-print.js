// The PDF half of the budget report's Export modal.
//
// There is no server-side PDF here and there deliberately never was. The report's
// five charts — both gauges, the monthly over/under, Totals by Year, Category by
// Year and the savings-rate trend — are built in the browser by report-charts.js,
// so a PDF rendered on the server would carry five blank boxes; every pure-PHP
// renderer runs no JavaScript, and the headless-browser answer wants ~400MB of
// image and 200-400MB of RSS on a 1-vCPU/2GB host whose compose file sets no
// mem_limit. The browser already holds the finished page, in vector SVG, with
// live text. Printing it *is* the high-fidelity export. See the report export
// rule in docs/budget-planner-rules.md.
//
// Everything else print needs is CSS. This module exists for the one thing a
// media query cannot do — change an attribute — plus the tear-down.

// The dark palette hangs off [data-bs-theme='dark'], so printing while in dark
// mode puts dark tokens on white paper: gray text on gray fills, and a gauge arc
// that vanishes. Flip the attribute for the duration instead of duplicating the
// whole --viz-* palette inside a print block, which would be a second copy to
// drift. Chart fills are written as var(--viz-…), so already-drawn SVG recolors
// at paint with no redraw.
let restoreTheme = null;

function beforePrint() {
    if (restoreTheme !== null) return;

    const html = document.documentElement;
    restoreTheme = html.getAttribute('data-bs-theme');
    html.setAttribute('data-bs-theme', 'light');
}

function afterPrint() {
    if (restoreTheme === null) return;

    const html = document.documentElement;
    if (restoreTheme === '') html.removeAttribute('data-bs-theme');
    else html.setAttribute('data-bs-theme', restoreTheme);

    restoreTheme = null;
}

// Bound rather than called inline so the flip also covers Ctrl-P and the
// browser's own File > Print, which never pass through the Export modal. Safari
// fires neither event, and simply prints in whatever theme is current — the
// figures are all still legible, which is why this is not worth a media-query
// listener shim.
window.addEventListener('beforeprint', beforePrint);
window.addEventListener('afterprint', afterPrint);

/**
 * Print, from the Export modal. The modal has to be *closed* first or its
 * backdrop lands in the capture as a gray wash over the whole page, and closing
 * it means releasing the scroll lock (the modal-scroll-lock rule) — window.print()
 * blocks, so a lock still held when it returns is a page that cannot scroll.
 *
 * Bootstrap's hide is animated, so the print waits on hidden.bs.modal rather
 * than a timeout.
 */
export function printFromModal(modalEl) {
    const modal = window.bootstrap?.Modal.getInstance(modalEl);

    if (!modal) {
        window.print();
        return;
    }

    modalEl.addEventListener('hidden.bs.modal', () => {
        window.releaseModalScrollLock?.();
        window.print();
    }, { once: true });

    modal.hide();
}
