// The idle-session warning for authenticated pages — see idle-session.js's
// header comment for why this is a sibling to session-expiry.js rather than
// an extension of it. As there, these tests drive the clock directly rather
// than trusting a setTimeout, since a background tab is exactly the case a
// real timer cannot be trusted in.

import { afterEach, beforeEach, describe, expect, test, vi } from 'vitest';
import { initIdleSession } from './idle-session';

const MINUTE = 60 * 1000;

class FakeToast {
    constructor(el) {
        this.el = el;
    }
    show() {
        this.el.classList.add('show');
    }
    hide() {
        this.el.classList.remove('show');
        this.el.dispatchEvent(new Event('hidden.bs.toast'));
    }
}

function render({ lifetimeMinutes = 120, armed = '1' } = {}) {
    document.body.innerHTML = `
        <div class="toast-container" id="toastContainer"></div>
        <div id="idleSessionConfig" hidden data-lifetime-minutes="${lifetimeMinutes}" data-armed="${armed}">
            <form method="post" action="/logout"></form>
        </div>`;
}

function setVisibility(state) {
    Object.defineProperty(document, 'visibilityState', {
        configurable: true,
        get: () => state,
    });
}

let clock;
let assign;

beforeEach(() => {
    clock = 0;
    setVisibility('visible');
    window.bootstrap = { Toast: FakeToast };
    vi.spyOn(HTMLFormElement.prototype, 'submit').mockImplementation(() => {});
    // Stubbed for every test, not just the ones that assert on it, so a stray
    // kick() anywhere never falls through to jsdom's real (unimplemented)
    // navigation and prints console noise unrelated to what the test covers.
    assign = vi.fn();
    vi.spyOn(window, 'location', 'get').mockReturnValue({ assign });
});

afterEach(() => {
    document.body.innerHTML = '';
    vi.restoreAllMocks();
    delete window.bootstrap;
});

const now = () => clock;

describe('initIdleSession', () => {
    test('says nothing on a page that has just loaded', () => {
        render();
        const instance = initIdleSession(now, vi.fn());

        instance.check();

        expect(document.querySelector('.toast')).toBeNull();
    });

    test('warns once the page is within the margin of the real deadline', () => {
        render({ lifetimeMinutes: 120 });
        const instance = initIdleSession(now, vi.fn());

        clock = 114 * MINUTE;
        instance.check();
        expect(document.querySelector('.toast')).toBeNull();

        clock = 116 * MINUTE;
        instance.check();
        expect(document.querySelector('.toast')).not.toBeNull();
    });

    test('measures from load rather than counting elapsed time', () => {
        render({ lifetimeMinutes: 120 });
        const instance = initIdleSession(now, vi.fn());

        clock = 9 * 60 * MINUTE;
        instance.check();

        expect(document.querySelector('.toast')).not.toBeNull();
    });

    test('a short lifetime does not render the page pre-warned', () => {
        render({ lifetimeMinutes: 4 });
        const instance = initIdleSession(now, vi.fn());

        instance.check();
        expect(document.querySelector('.toast')).toBeNull();

        clock = 3 * MINUTE;
        instance.check();
        expect(document.querySelector('.toast')).not.toBeNull();
    });

    test('holds the warning back while the tab is hidden', () => {
        render();
        const instance = initIdleSession(now, vi.fn());
        clock = 200 * MINUTE;

        setVisibility('hidden');
        instance.check();
        expect(document.querySelector('.toast')).toBeNull();

        setVisibility('visible');
        instance.check();
        expect(document.querySelector('.toast')).not.toBeNull();
    });

    test('stay signed in, on success, re-arms and removes the toast', async () => {
        render({ lifetimeMinutes: 120 });
        const keepAlive = vi.fn().mockResolvedValue(true);
        const instance = initIdleSession(now, keepAlive);

        clock = 116 * MINUTE;
        instance.check();
        expect(document.querySelector('.toast')).not.toBeNull();

        document.querySelector('[data-idle-stay]').click();
        await Promise.resolve();
        await Promise.resolve();

        expect(keepAlive).toHaveBeenCalledOnce();
        expect(document.querySelector('.toast')).toBeNull();

        // Re-armed from the moment of the successful touch, not the original
        // load — the warning should not reappear at the old deadline.
        clock = 116 * MINUTE + MINUTE;
        instance.check();
        expect(document.querySelector('.toast')).toBeNull();
    });

    test('stay signed in, on failure, kicks immediately', async () => {
        render({ lifetimeMinutes: 120 });
        const keepAlive = vi.fn().mockResolvedValue(false);
        const instance = initIdleSession(now, keepAlive);

        clock = 116 * MINUTE;
        instance.check();
        document.querySelector('[data-idle-stay]').click();
        await Promise.resolve();
        await Promise.resolve();

        expect(assign).toHaveBeenCalledWith('/login?reason=idle-timeout');
    });

    test('sign out now submits the hidden logout form', () => {
        render({ lifetimeMinutes: 120 });
        const instance = initIdleSession(now, vi.fn());

        clock = 116 * MINUTE;
        instance.check();
        document.querySelector('[data-idle-signout]').click();

        expect(HTMLFormElement.prototype.submit).toHaveBeenCalled();
    });

    test('an ignored warning that turns out still-alive re-arms silently, no kick', async () => {
        render({ lifetimeMinutes: 120 });
        const keepAlive = vi.fn().mockResolvedValue(true);
        const instance = initIdleSession(now, keepAlive);

        clock = 116 * MINUTE;
        instance.check();
        expect(document.querySelector('.toast')).not.toBeNull();

        clock = 120 * MINUTE;
        instance.check();
        await Promise.resolve();
        await Promise.resolve();

        expect(keepAlive).toHaveBeenCalledOnce();
        expect(assign).not.toHaveBeenCalled();
    });

    test('an ignored warning confirmed dead redirects to the idle-timeout login page', async () => {
        render({ lifetimeMinutes: 120 });
        const keepAlive = vi.fn().mockResolvedValue(false);
        const instance = initIdleSession(now, keepAlive);

        clock = 116 * MINUTE;
        instance.check();
        clock = 120 * MINUTE;
        instance.check();
        await Promise.resolve();
        await Promise.resolve();

        expect(assign).toHaveBeenCalledWith('/login?reason=idle-timeout');
    });

    test('typing in an open modal form throttles the keep-alive touch', () => {
        render({ lifetimeMinutes: 120 });
        document.body.insertAdjacentHTML('beforeend', `
            <div class="modal" id="debtModal">
                <form data-modal-form><input id="amount"></form>
            </div>`);
        const keepAlive = vi.fn().mockResolvedValue(true);
        initIdleSession(now, keepAlive);

        const modal = document.getElementById('debtModal');
        const input = document.getElementById('amount');
        modal.dispatchEvent(new Event('show.bs.modal', { bubbles: true }));

        input.dispatchEvent(new Event('input', { bubbles: true }));
        input.dispatchEvent(new Event('input', { bubbles: true }));
        input.dispatchEvent(new Event('input', { bubbles: true }));
        expect(keepAlive).toHaveBeenCalledOnce();

        clock = 3 * MINUTE + MINUTE;
        input.dispatchEvent(new Event('input', { bubbles: true }));
        expect(keepAlive).toHaveBeenCalledTimes(2);
    });

    test('typing in a modal form that is not open does nothing', () => {
        render({ lifetimeMinutes: 120 });
        document.body.insertAdjacentHTML('beforeend', `
            <div class="modal" id="debtModal">
                <form data-modal-form><input id="amount"></form>
            </div>`);
        const keepAlive = vi.fn().mockResolvedValue(true);
        initIdleSession(now, keepAlive);

        document.getElementById('amount').dispatchEvent(new Event('input', { bubbles: true }));

        expect(keepAlive).not.toHaveBeenCalled();
    });

    test('a remember-me browser is suppressed entirely', () => {
        render({ armed: '0' });

        expect(initIdleSession(now, vi.fn())).toBeNull();
    });

    test('does nothing on a page that carries no config', () => {
        document.body.innerHTML = '<p>no authenticated layout here</p>';

        expect(initIdleSession(now, vi.fn())).toBeNull();
    });
});
