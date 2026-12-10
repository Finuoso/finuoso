// The sticky grid header: a copy of the thead, parked under the navbar while
// the real one is out of view. See the sticky-header rule in
// docs/frontend-rules.md for why it is a copy and not position: sticky.
//
// jsdom has no layout, so every box the module reads is stubbed: the navbar's,
// the scroller's and the thead's rects, and each heading's offsetWidth. A test
// moves the page by changing those and firing scroll, which is all sync()
// listens to. Like grid-zoom.test.js, each test imports a fresh module and
// removes the last one's listeners.

import { afterEach, beforeEach, expect, it, vi } from 'vitest';

let listeners = [];

beforeEach(() => {
    vi.resetModules();
    document.documentElement.style.removeProperty('--grid-zoom');
    document.documentElement.style.removeProperty('--navbar-height');

    const add = EventTarget.prototype.addEventListener;
    vi.spyOn(EventTarget.prototype, 'addEventListener').mockImplementation(function (...args) {
        listeners.push([this, ...args]);
        return add.apply(this, args);
    });

    vi.stubGlobal('ResizeObserver', class {
        observe() {}

        disconnect() {}
    });
});

afterEach(() => {
    for (const [target, ...args] of listeners) target.removeEventListener(...args);
    listeners = [];
    vi.restoreAllMocks();
    vi.unstubAllGlobals();
});

const rect = (el, box) => {
    el.getBoundingClientRect = () => ({ left: 0, top: 0, bottom: 0, height: 0, width: 0, ...box() });
};

/**
 * A fixed navbar `nav` px tall over a grid whose headings sit `layout.head` px
 * from the top of the viewport and whose bottom edge is at `layout.bottom`.
 */
async function mount({ nav = 56, position = 'fixed', stickyNav = null, head = 200, bottom = 900 } = {}) {
    document.body.innerHTML = `
        <nav class="navbar fixed-top" style="position: ${position}"></nav>
        ${stickyNav === null ? '' : '<div class="sticky-year-nav"></div>'}
        <div class="grid-stack">
            <div class="zoomable-grid sticky-head">
                <table class="table tracking-table">
                    <thead><tr><th class="sticky-col">Category</th><th data-month="1">Jan</th><th data-month="2">Feb</th></tr></thead>
                    <tbody><tr><td>Rent</td><td>1</td><td>2</td></tr></tbody>
                </table>
            </div>
        </div>`;

    const layout = { head, bottom };
    const grid = document.querySelector('.zoomable-grid');
    const table = grid.querySelector('table');

    rect(document.querySelector('.navbar'), () => ({ bottom: nav, height: nav }));
    if (stickyNav !== null) rect(document.querySelector('.sticky-year-nav'), () => ({ height: stickyNav }));
    rect(grid, () => ({ left: 16, top: layout.head, bottom: layout.bottom }));
    rect(table.tHead, () => ({ top: layout.head }));
    Object.defineProperty(grid, 'clientWidth', { value: 600 });
    Object.defineProperty(table, 'offsetWidth', { value: 1300 });
    [...table.tHead.rows[0].cells].forEach((cell, i) => Object.defineProperty(cell, 'offsetWidth', { value: [220, 90, 95][i] }));

    const { initStickyHead } = await import('./sticky-head');
    initStickyHead();

    return { grid, table, layout };
}

const bar = () => document.querySelector('.grid-head-clone');
const scroll = (layout, head) => {
    layout.head = head;
    window.dispatchEvent(new Event('scroll'));
};

it('publishes the navbar height for the CSS-only stickies, and zero for a navbar that scrolls away', async () => {
    await mount({ nav: 61 });
    expect(document.documentElement.style.getPropertyValue('--navbar-height')).toBe('61px');

    vi.resetModules();
    await mount({ nav: 61, position: 'static' });
    expect(document.documentElement.style.getPropertyValue('--navbar-height')).toBe('0px');
});

it('builds an inert copy of the headings beside the grid, hidden while the real ones show', async () => {
    const { grid } = await mount();

    expect(bar().getAttribute('aria-hidden')).toBe('true');
    expect(bar().nextElementSibling).toBe(grid);
    expect(bar().querySelector('table').className).toBe('table tracking-table');
    expect([...bar().querySelectorAll('th')].map((th) => th.textContent)).toEqual(['Category', 'Jan', 'Feb']);
    expect(bar().hidden).toBe(true);
});

it('shows the copy once the headings pass under the navbar, sized and placed like the real ones', async () => {
    const { grid, layout } = await mount();
    grid.scrollLeft = 140;

    scroll(layout, -300);

    expect(bar().hidden).toBe(false);
    expect(bar().style.top).toBe('56px');
    expect(bar().style.left).toBe('16px');
    expect(bar().style.width).toBe('600px');
    expect(bar().querySelector('table').style.width).toBe('1300px');
    expect([...bar().querySelectorAll('th')].map((th) => th.style.width)).toEqual(['220px', '90px', '95px']);
    // Scrolled, not transformed, so the copied frozen column pins as the real one does.
    expect(bar().scrollLeft).toBe(140);
    expect(bar().querySelector('table').style.tableLayout).toBe('fixed');
});

it('follows the grid scrolling sideways', async () => {
    const { grid, layout } = await mount();
    scroll(layout, -300);

    grid.scrollLeft = 75;
    grid.dispatchEvent(new Event('scroll'));

    expect(bar().scrollLeft).toBe(75);
});

it('hides again once the grid has scrolled past', async () => {
    const { layout } = await mount();
    scroll(layout, -300);
    expect(bar().hidden).toBe(false);

    layout.bottom = 40;
    scroll(layout, -1200);

    expect(bar().hidden).toBe(true);
});

it('parks under a sticky year header as well as the navbar', async () => {
    const { layout } = await mount({ nav: 56, stickyNav: 70 });

    scroll(layout, 100); // under 126, though clear of the navbar alone
    expect(bar().hidden).toBe(false);
    expect(bar().style.top).toBe('126px');
});

it("writes its position in the zoomed grid's own pixels", async () => {
    document.documentElement.style.setProperty('--grid-zoom', '0.5');
    const { layout } = await mount();

    scroll(layout, -300);

    expect(bar().style.top).toBe('112px');
    expect(bar().style.left).toBe('32px');
});

it('carries a class the page adds to a heading later, such as a selected month', async () => {
    const { table, layout } = await mount();
    table.tHead.rows[0].cells[2].classList.add('month-selected');

    scroll(layout, -300);

    expect(bar().querySelectorAll('th')[2].className).toBe('month-selected');
});

it('builds nothing on a page whose grid has not opted in', async () => {
    document.body.innerHTML = '<div class="zoomable-grid"><table><thead><tr><th>A</th></tr></thead></table></div>';
    const { initStickyHead } = await import('./sticky-head');

    initStickyHead();

    expect(bar()).toBeNull();
});
