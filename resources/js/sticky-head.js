// Keeps a wide grid's column headings on screen, parked under the navbar, while the page
// scrolls past them.
//
// The obvious implementation — `position: sticky` on the `thead` — cannot work here, and
// it is worth knowing why before anyone "simplifies" this away. `.table-responsive` is
// `overflow-x: auto`, and the spec computes the other axis to `auto` when one of them is
// not `visible`. So the scroller is a scroll container in *both* directions, and a sticky
// header inside it pins to the table's own scrollport rather than the viewport's: it
// rides off the top of the screen with the table. Two earlier attempts went that way —
// one capped the scroller's height so it became the vertical scroller (worked, but spent
// the screen space the headings were meant to make useful), the other dropped `overflow`
// to `visible` whenever the table happened to fit (worked, but only on screens wide
// enough, which is exactly the case that needs it least).
//
// So: a copy of the `thead` in its own fixed-position table, shown only while the real
// one is out of view. The real header stays in the document and keeps the semantics; the
// copy is aria-hidden and inert, and exists purely to be looked at.

// Where anything parked under the navbar sits. Measured rather than assumed: `body`'s
// padding-top is the navbar's height plus air, and the navbar's own height moves with the
// user's font size, so a hardcoded 3.5rem parks the thing *behind* the bar for anyone
// whose navbar renders taller — invisible, and indistinguishable from the feature being
// broken. Zero when the navbar is static, which is the short-landscape case: it scrolls
// away, so there is nothing to park under.
function navbarBottom() {
    const nav = document.querySelector('.navbar.fixed-top');
    if (!nav || getComputedStyle(nav).position !== 'fixed') return 0;

    return nav.getBoundingClientRect().bottom;
}

// Published for the CSS-only stickies that need the same offset but no other machinery —
// `.sticky-year-nav` on the budget planner and the budget report. They fall back to
// 3.5rem, which is right for a default navbar and only ever wrong by a few pixels before
// this lands.
function publishNavbarHeight() {
    document.documentElement.style.setProperty('--navbar-height', `${navbarBottom()}px`);
}

// Where a *cloned grid header* parks — one step further down than the navbar alone when
// the page also carries a `.sticky-year-nav` (the budget report, which is sticky at
// --navbar-height and stays on screen once scrolled past). Its own height is variable —
// the "Return to current year" link only renders off the calendar year — so it is
// measured here rather than assumed, the same reasoning navbarBottom() applies to the
// navbar itself. By the time the clone would show, the grid has scrolled up past the
// navbar, which means the sticky nav above it in the document has too and is already
// stuck, so adding its current rendered height is always correct.
function parkedTop() {
    const stickyNav = document.querySelector('.sticky-year-nav');

    return navbarBottom() + (stickyNav?.getBoundingClientRect().height ?? 0);
}

// The scroller carries `zoom`, and so must the copy — otherwise its type renders at full
// size in columns sized for 60%. That means every length written to the copy is in its
// own (zoomed) pixels, so device-pixel measurements have to be divided back out.
function zoomLevel() {
    const raw = parseFloat(getComputedStyle(document.documentElement).getPropertyValue('--grid-zoom'));

    return Number.isFinite(raw) && raw > 0 ? raw : 1;
}

function build(grid, table) {
    const bar = document.createElement('div');
    bar.className = 'grid-head-clone';
    bar.hidden = true;
    // Inert in every sense: the real header is what screen readers and the tab order
    // see, and a click here would land on a copy of a cell rather than the cell.
    bar.setAttribute('aria-hidden', 'true');

    const clone = document.createElement('table');
    clone.className = table.className;
    clone.appendChild(table.tHead.cloneNode(true));
    // Fixed layout so the widths written below are obeyed rather than renegotiated
    // against the copy's own (much shorter) content.
    clone.style.tableLayout = 'fixed';
    bar.appendChild(clone);

    // Inside .grid-stack, above the scroller: it is positioned fixed, so the DOM slot
    // only decides paint order among siblings.
    grid.parentElement.insertBefore(bar, grid);

    return { bar, clone };
}

export function initStickyHead() {
    // Unconditional: the planner's sticky year header needs this offset and has no grid.
    publishNavbarHeight();
    window.addEventListener('resize', publishNavbarHeight);

    const grid = document.querySelector('.zoomable-grid.sticky-head');
    const table = grid?.querySelector('table');
    if (!table?.tHead) return;

    const { bar, clone } = build(grid, table);
    const sourceCells = [...table.tHead.rows[0].cells];
    const cloneCells = [...clone.tHead.rows[0].cells];

    function sync() {
        const top = parkedTop();
        const gridBox = grid.getBoundingClientRect();
        const headBox = table.tHead.getBoundingClientRect();

        // Show it only once the real headings have gone under the park line, and only
        // while some of the grid is still on screen — a copy hovering over the page
        // after the table has scrolled past is worse than no copy.
        const show = headBox.top < top && gridBox.bottom > top;
        bar.hidden = !show;
        if (!show) return;

        const zoom = zoomLevel();
        bar.style.top = `${top / zoom}px`;
        bar.style.left = `${gridBox.left / zoom}px`;
        // clientWidth, not the border box: the copy must not sit over the scroller's
        // scrollbar, if this platform draws one that takes space.
        bar.style.width = `${grid.clientWidth}px`;

        // offsetWidth is already in the source cell's own zoomed pixels, which is the
        // coordinate space the copy is being written in — so these need no conversion.
        sourceCells.forEach((cell, i) => {
            cloneCells[i].style.width = `${cell.offsetWidth}px`;
            // The copy is built once, from cloneNode, so a class the page adds
            // to a heading later never reaches it — the worksheet's selected
            // month columns are the first case, and the symptom is a highlight
            // that vanishes the moment the real headings scroll under the
            // navbar. Repainting from the source on every sync is self-healing
            // and costs nothing beside the width write already here.
            cloneCells[i].className = cell.className;
        });
        clone.style.width = `${table.offsetWidth}px`;
        // The copy is *scrolled* to match rather than dragged with a transform, and on
        // these grids the difference is the whole frozen column. `.grid-head-clone` is
        // `overflow: hidden`, which is still a scrollport — so setting its scrollLeft
        // reproduces the real scroller exactly, `position: sticky` included, and the
        // copied `.sticky-col` heading pins at the left edge the way the real one does.
        // A transform moves the cell too: sticky resolves against a scrollport that
        // never scrolls, so the frozen heading slid off with everything else and every
        // remaining heading sat one frozen-column-width out of line with its data.
        // scrollLeft is in the element's own (zoomed) pixels on both sides, so it
        // transfers straight across with no conversion — see zoomLevel() above.
        bar.scrollLeft = grid.scrollLeft;
    }

    sync();

    window.addEventListener('scroll', sync, { passive: true });
    window.addEventListener('resize', sync);
    // The horizontal half: the copy has to track the scroller it is standing in for.
    grid.addEventListener('scroll', sync, { passive: true });
    // Catches a zoom level being applied, the toolbar rewrapping, rows being added — the
    // grid's own box is the one thing all of those move.
    new ResizeObserver(sync).observe(grid);
}
