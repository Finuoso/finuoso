// The help pop-out.
//
// The PHP suite proves the button is drawn and the window is bare; everything
// that happens after the click is only reachable from here — where the
// launching tab goes, that a blocked popup leaves it alone, and that links in
// the window stay in the window or drive the opener.
//
// jsdom's own location cannot be moved around, so each test hands the module a
// small stand-in window over the real document.

import { afterEach, beforeEach, describe, expect, test, vi } from 'vitest';
import {
    ENTRY_KEY,
    RETURN_KEY,
    WINDOW_NAME,
    initHelpPopout,
    rememberPage,
    resolveReturn,
} from './help-popout';

const showToast = vi.fn();
vi.mock('./toast', () => ({ showToast: (...args) => showToast(...args) }));

const ORIGIN = 'http://finuoso.test';

function memoryStorage(initial = {}) {
    const data = new Map(Object.entries(initial));

    return {
        getItem: (k) => (data.has(k) ? data.get(k) : null),
        setItem: (k, v) => data.set(k, String(v)),
        removeItem: (k) => data.delete(k),
        data,
    };
}

function fakeWindow(path, { storage = memoryStorage(), opener = null, popup = { focus: vi.fn() } } = {}) {
    const url = new URL(path, ORIGIN);

    return {
        document,
        sessionStorage: storage,
        opener,
        open: vi.fn(() => popup),
        location: {
            href: url.href,
            pathname: url.pathname,
            origin: url.origin,
            assign: vi.fn(),
        },
    };
}

function button(attrs = '') {
    document.body.innerHTML = `
        <a href="${ORIGIN}/help/budget-planner?popout=1" target="finuoso-help" data-help-popout ${attrs}>
            <svg><path /></svg>
        </a>`;

    return document.querySelector('[data-help-popout]');
}

let popout;

beforeEach(() => {
    showToast.mockClear();
    document.body.className = '';
});

afterEach(() => {
    popout?.destroy();
    popout = null;
});

describe('resolveReturn', () => {
    test('goes back to where the reader was when they popped out the page they entered on', () => {
        expect(resolveReturn({
            current: '/help/budget-planner',
            entry: '/help/budget-planner',
            returnTo: `${ORIGIN}/tracking/2026`,
            cta: `${ORIGIN}/budget`,
        })).toBe(`${ORIGIN}/tracking/2026`);
    });

    test('goes to the topic\'s call to action once the reader has browsed around help', () => {
        expect(resolveReturn({
            current: '/help/retirement',
            entry: '/help',
            returnTo: `${ORIGIN}/dashboard`,
            cta: `${ORIGIN}/retirement`,
        })).toBe(`${ORIGIN}/retirement`);
    });

    test('browsing around to a topic with no call to action still goes back', () => {
        expect(resolveReturn({
            current: '/help/import-ledger-csv',
            entry: '/help',
            returnTo: `${ORIGIN}/dashboard`,
            cta: null,
        })).toBe(`${ORIGIN}/dashboard`);
    });

    test('with nothing remembered, the landing page', () => {
        expect(resolveReturn({ current: '/help', entry: null, returnTo: null, cta: null })).toBe('/');
    });

    test('a call to action with no entry recorded is not evidence of browsing', () => {
        expect(resolveReturn({ current: '/help/x', entry: null, returnTo: null, cta: `${ORIGIN}/budget` })).toBe('/');
    });
});

describe('rememberPage', () => {
    test('a page that is not help becomes the return point and resets the entry', () => {
        const storage = memoryStorage({ [ENTRY_KEY]: '/help' });

        rememberPage(fakeWindow('/budget/2026?x=1', { storage }));

        expect(storage.getItem(RETURN_KEY)).toBe(`${ORIGIN}/budget/2026?x=1`);
        expect(storage.getItem(ENTRY_KEY)).toBeNull();
    });

    test('the first help page is the entry, and later ones do not replace it', () => {
        const storage = memoryStorage({ [RETURN_KEY]: `${ORIGIN}/dashboard` });

        rememberPage(fakeWindow('/help', { storage }));
        rememberPage(fakeWindow('/help/chapter/budgeting', { storage }));

        expect(storage.getItem(ENTRY_KEY)).toBe('/help');
        expect(storage.getItem(RETURN_KEY)).toBe(`${ORIGIN}/dashboard`);
    });

    test('a refused storage is survived', () => {
        const win = fakeWindow('/budget');
        Object.defineProperty(win, 'sessionStorage', { get() { throw new Error('SecurityError'); } });

        expect(() => rememberPage(win)).not.toThrow();
    });
});

describe('the pop-out button', () => {
    test('opens a minimal named window and sends this tab back to where it was', () => {
        const storage = memoryStorage({ [RETURN_KEY]: `${ORIGIN}/tracking/2026` });
        const win = fakeWindow('/help/budget-planner', { storage });
        const link = button();
        popout = initHelpPopout(win);

        link.querySelector('path').dispatchEvent(new MouseEvent('click', { bubbles: true, cancelable: true }));

        expect(win.open).toHaveBeenCalledWith(link.href, WINDOW_NAME, expect.stringContaining('popup'));
        expect(win.location.assign).toHaveBeenCalledWith(`${ORIGIN}/tracking/2026`);
    });

    test('after browsing help, sends this tab to the topic\'s call to action', () => {
        const storage = memoryStorage({ [RETURN_KEY]: `${ORIGIN}/dashboard`, [ENTRY_KEY]: '/help' });
        const win = fakeWindow('/help/budget-planner', { storage });
        button(`data-popout-return="${ORIGIN}/budget"`);
        popout = initHelpPopout(win);

        document.querySelector('[data-help-popout]').click();

        expect(win.location.assign).toHaveBeenCalledWith(`${ORIGIN}/budget`);
    });

    test('a remembered page on another site is not trusted', () => {
        const storage = memoryStorage({ [RETURN_KEY]: 'https://elsewhere.test/' });
        const win = fakeWindow('/help', { storage });
        button();
        popout = initHelpPopout(win);

        document.querySelector('[data-help-popout]').click();

        expect(win.location.assign).toHaveBeenCalledWith('/');
    });

    test('a blocked popup leaves this tab where it is and says why', () => {
        const win = fakeWindow('/help', { popup: null });
        button();
        popout = initHelpPopout(win);

        document.querySelector('[data-help-popout]').click();

        expect(win.location.assign).not.toHaveBeenCalled();
        expect(showToast).toHaveBeenCalledWith(expect.stringContaining('blocked'), expect.anything());
    });

    test('a modified click is left to the browser', () => {
        const win = fakeWindow('/help');
        button();
        popout = initHelpPopout(win);

        const event = new MouseEvent('click', { bubbles: true, cancelable: true, ctrlKey: true });
        document.querySelector('[data-help-popout]').dispatchEvent(event);

        expect(win.open).not.toHaveBeenCalled();
        expect(event.defaultPrevented).toBe(false);
    });
});

describe('inside the pop-out', () => {
    function mountWindow() {
        document.body.className = 'help-popout';
        document.body.innerHTML = `
            <a id="relative" href="/help/insurance-kind-liability">Liability</a>
            <a id="absolute" href="${ORIGIN}/help/chapter/budgeting">Budgeting</a>
            <a id="cta" href="${ORIGIN}/budget">Open the planner</a>
            <a id="external" href="https://example.test/help/x">Elsewhere</a>`;
    }

    test('help links keep the window bare', () => {
        mountWindow();
        popout = initHelpPopout(fakeWindow('/help/insurance-needs-analysis?popout=1'));

        expect(document.getElementById('relative').href).toBe(`${ORIGIN}/help/insurance-kind-liability?popout=1`);
        expect(document.getElementById('absolute').href).toBe(`${ORIGIN}/help/chapter/budgeting?popout=1`);
        expect(document.getElementById('external').getAttribute('href')).toBe('https://example.test/help/x');
    });

    test('does not record itself as somewhere to return to', () => {
        mountWindow();
        const storage = memoryStorage();
        popout = initHelpPopout(fakeWindow('/help?popout=1', { storage }));

        expect(storage.data.size).toBe(0);
    });

    test('any other page of ours opens in the tab that launched the window', () => {
        mountWindow();
        const opener = { closed: false, focus: vi.fn(), location: { assign: vi.fn() } };
        const win = fakeWindow('/help/budget-planner?popout=1', { opener });
        popout = initHelpPopout(win);

        document.getElementById('cta').click();

        expect(opener.location.assign).toHaveBeenCalledWith(`${ORIGIN}/budget`);
        expect(opener.focus).toHaveBeenCalled();
        expect(win.open).not.toHaveBeenCalled();
    });

    test('with the launching tab closed, a new tab instead', () => {
        mountWindow();
        const win = fakeWindow('/help/budget-planner?popout=1', { opener: { closed: true } });
        popout = initHelpPopout(win);

        document.getElementById('cta').click();

        expect(win.open).toHaveBeenCalledWith(`${ORIGIN}/budget`, '_blank');
    });
});
