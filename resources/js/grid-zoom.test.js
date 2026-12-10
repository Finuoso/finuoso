// The grid zoom control: whether it is offered, what Fit lands on, and which
// levels are remembered. See the grid zoom rule in docs/frontend-rules.md.
//
// jsdom has no layout, so the scroller's widths are modelled the way a browser
// reports them under CSS zoom: in the scroller's *own* pixels. Its box is the
// parent's width divided by the level, and its content is the table's natural
// width, so scrollWidth collapses to clientWidth once the table fits. That
// collapse is the trap overflowAtFullSize() exists for, and the model is what
// lets a test fall into it.
//
// The module keeps its grid and controls at module scope and listens on
// document, so each test imports a fresh copy and takes the last copy's
// listeners away: a stale step listener would count every click twice.

import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';

const KEY = 'finuoso-grid-zoom';

let listeners = [];
let resize = null;

beforeEach(() => {
    vi.resetModules();
    localStorage.clear();
    document.documentElement.style.removeProperty('--grid-zoom');

    const add = EventTarget.prototype.addEventListener;
    vi.spyOn(EventTarget.prototype, 'addEventListener').mockImplementation(function (...args) {
        listeners.push([this, ...args]);
        return add.apply(this, args);
    });

    resize = null;
    vi.stubGlobal('ResizeObserver', class {
        constructor(callback) {
            resize = callback;
        }

        observe() {}

        disconnect() {}
    });
    vi.stubGlobal('CSS', { supports: (property) => property === 'zoom' });
});

afterEach(() => {
    for (const [target, ...args] of listeners) target.removeEventListener(...args);
    listeners = [];
    vi.restoreAllMocks();
    vi.unstubAllGlobals();
});

const zoom = () => Number(document.documentElement.style.getPropertyValue('--grid-zoom'));
const control = () => document.querySelector('[data-grid-zoom]');
const readout = () => document.querySelector('[data-grid-zoom-fit]').textContent;
const button = (step) => document.querySelector(`[data-grid-zoom-step="${step}"]`);
const click = (el) => el.dispatchEvent(new MouseEvent('click', { bubbles: true }));

/** A page with one zoomable grid: a scroller `screen` px wide holding a table `table` px wide. */
async function mount({ screen, table }) {
    document.body.innerHTML = `
        <div data-grid-zoom hidden>
            <button data-grid-zoom-step="-10">-</button>
            <button data-grid-zoom-fit>100%</button>
            <button data-grid-zoom-step="10">+</button>
        </div>
        <div class="grid-stack"><div class="zoomable-grid"><table></table></div></div>`;

    const page = { screen, table };
    const grid = document.querySelector('.zoomable-grid');
    Object.defineProperty(grid, 'clientWidth', { get: () => page.screen / (zoom() || 1) });
    Object.defineProperty(grid, 'scrollWidth', { get: () => Math.max(page.table, grid.clientWidth) });

    const { initGridZoom } = await import('./grid-zoom');
    initGridZoom();

    return page;
}

describe('whether the control is offered', () => {
    it('stays hidden on a screen the grid already fits, at full size', async () => {
        await mount({ screen: 1400, table: 1300 });

        expect(control().hidden).toBe(true);
        expect(zoom()).toBe(1);
    });

    it('ignores a hair of sub-pixel overflow', async () => {
        await mount({ screen: 1300, table: 1302 });

        expect(control().hidden).toBe(true);
    });

    it('appears where the grid overflows, at the level remembered', async () => {
        localStorage.setItem(KEY, '70');
        await mount({ screen: 600, table: 1300 });

        expect(control().hidden).toBe(false);
        expect(zoom()).toBe(0.7);
        expect(readout()).toBe('70%');
    });

    it('reads a stored level that is not a step as full size', async () => {
        localStorage.setItem(KEY, '55');
        await mount({ screen: 600, table: 1300 });

        expect(zoom()).toBe(1);
        expect(readout()).toBe('100%');
    });

    it('stays hidden, and zooms nothing, in a browser without CSS zoom', async () => {
        vi.stubGlobal('CSS', { supports: () => false });
        localStorage.setItem(KEY, '60');
        await mount({ screen: 600, table: 1300 });

        expect(control().hidden).toBe(true);
        expect(zoom()).toBe(0);
    });
});

describe('the level', () => {
    it('is not overwritten by a wide screen that only borrows full size', async () => {
        localStorage.setItem(KEY, '60');
        await mount({ screen: 1400, table: 1300 });

        expect(zoom()).toBe(1);
        expect(localStorage.getItem(KEY)).toBe('60');
    });

    it('is put back when a rotation makes the grid overflow again', async () => {
        localStorage.setItem(KEY, '60');
        const page = await mount({ screen: 600, table: 1300 });
        expect(zoom()).toBe(0.6);

        page.screen = 1400;
        resize();
        expect(control().hidden).toBe(true);
        expect(zoom()).toBe(1);

        page.screen = 600;
        resize();
        expect(control().hidden).toBe(false);
        expect(zoom()).toBe(0.6);
    });

    it('steps by ten and stops at both ends, disabling the button there', async () => {
        await mount({ screen: 600, table: 1300 });
        expect(button(10).disabled).toBe(true);

        click(button(-10));
        expect(zoom()).toBe(0.9);
        expect(localStorage.getItem(KEY)).toBe('90');
        expect(button(10).disabled).toBe(false);

        for (let i = 0; i < 6; i++) click(button(-10));
        expect(zoom()).toBe(0.5);
        expect(readout()).toBe('50%');
        expect(button(-10).disabled).toBe(true);
    });
});

describe('Fit', () => {
    it('snaps down to the step that shows the whole grid, and remembers it', async () => {
        await mount({ screen: 900, table: 1300 }); // 69% would fit

        click(document.querySelector('[data-grid-zoom-fit]'));

        expect(zoom()).toBe(0.6);
        expect(readout()).toBe('60%');
        expect(localStorage.getItem(KEY)).toBe('60');
    });

    it('never goes below the floor', async () => {
        await mount({ screen: 300, table: 1300 });

        click(document.querySelector('[data-grid-zoom-fit]'));

        expect(zoom()).toBe(0.5);
    });

    // At 50% this grid already fits, so measured at the level applied its
    // overflow ratio is 1 and Fit would answer "100%". Measured at full size it
    // zooms back in to the largest step that still fits.
    it('measures at full size, so pressed at a level that already fits it zooms back in', async () => {
        localStorage.setItem(KEY, '50');
        await mount({ screen: 900, table: 1300 });
        expect(zoom()).toBe(0.5);

        click(document.querySelector('[data-grid-zoom-fit]'));

        expect(zoom()).toBe(0.6);
    });
});

it('does nothing on a page without a zoomable grid', async () => {
    document.body.innerHTML = '<div data-grid-zoom hidden></div>';
    const { initGridZoom } = await import('./grid-zoom');

    expect(() => initGridZoom()).not.toThrow();
    expect(control().hidden).toBe(true);
    expect(resize).toBeNull();
});
