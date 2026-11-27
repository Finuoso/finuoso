// The pre-emptive half of the expired-sign-in-page handling: the warning that
// goes up before a password is typed into a form whose CSRF token has died.
//
// Worth covering here rather than trusting, because the one condition it exists
// to detect — a login page parked in a background tab for hours — is also the
// condition under which the obvious implementation (a setTimeout for the
// lifetime) silently does not fire. These tests drive the clock directly, which
// is the whole reason initSessionExpiry takes a `now`.

import { afterEach, beforeEach, describe, expect, test, vi } from 'vitest';
import { initSessionExpiry } from './session-expiry';

const MINUTE = 60 * 1000;

function render(lifetimeMinutes = 120) {
    document.body.innerHTML = `
        <div id="sessionExpiryWarning" class="alert d-none"
             data-lifetime-minutes="${lifetimeMinutes}">
            <button data-session-expiry-reload>Reload the page</button>
        </div>`;
    return document.getElementById('sessionExpiryWarning');
}

// jsdom starts every document visible, but check() reads the property directly
// and one test needs it to say otherwise.
function setVisibility(state) {
    Object.defineProperty(document, 'visibilityState', {
        configurable: true,
        get: () => state,
    });
}

let clock;

beforeEach(() => {
    clock = 0;
    setVisibility('visible');
});

afterEach(() => {
    document.body.innerHTML = '';
    vi.restoreAllMocks();
});

const now = () => clock;
const insecure = () => false;

describe('initSessionExpiry', () => {
    test('says nothing on a page that has just loaded', () => {
        const warning = render();

        initSessionExpiry(now, insecure).check();

        expect(warning.classList.contains('d-none')).toBe(true);
    });

    test('warns once the page is within the margin of the real deadline', () => {
        const warning = render(120);
        const instance = initSessionExpiry(now, insecure);

        // 114 minutes: still inside the 115-minute deadline (120 less the
        // 5-minute margin), so the form is worth typing into.
        clock = 114 * MINUTE;
        expect(instance.check()).toBe(false);
        expect(warning.classList.contains('d-none')).toBe(true);

        // 116: past the deadline but not yet past the server's own 120, which is
        // exactly the window the margin buys — the reader is told before the
        // token actually dies rather than after.
        clock = 116 * MINUTE;
        expect(instance.check()).toBe(true);
        expect(warning.classList.contains('d-none')).toBe(false);
    });

    test('measures from load rather than counting elapsed time', () => {
        // The failure this pins: a background tab's timers are throttled, so any
        // implementation that accumulates ticks under-counts precisely when the
        // page has been ignored longest. One jump straight past the deadline
        // stands in for a tab that was never scheduled at all.
        const warning = render(120);
        const instance = initSessionExpiry(now, insecure);

        clock = 9 * 60 * MINUTE;

        expect(instance.check()).toBe(true);
        expect(warning.classList.contains('d-none')).toBe(false);
    });

    test('a bfcache restore re-checks against the original load time', () => {
        // A back-navigation restores the DOM without re-running the module, so
        // `loadedAt` is still the first load — and pageshow is the only signal
        // that anything happened.
        const warning = render(120);
        initSessionExpiry(now, insecure);

        clock = 200 * MINUTE;
        window.dispatchEvent(new Event('pageshow'));

        expect(warning.classList.contains('d-none')).toBe(false);
    });

    test('holds the warning back while the tab is hidden', () => {
        // Revealing it underneath a hidden tab is how it goes unread: the reader
        // returns to a page that looks unchanged. The next visibility change
        // shows it.
        const warning = render(120);
        const instance = initSessionExpiry(now, insecure);
        clock = 200 * MINUTE;

        setVisibility('hidden');
        expect(instance.check()).toBe(false);
        expect(warning.classList.contains('d-none')).toBe(true);

        setVisibility('visible');
        document.dispatchEvent(new Event('visibilitychange'));
        expect(warning.classList.contains('d-none')).toBe(false);
    });

    test('a short lifetime does not render the page pre-expired', () => {
        // The margin is longer than the whole window here. Without the floor the
        // deadline would land before the load and the alert would be up on a
        // form that has not been sat on at all.
        const warning = render(4);
        const instance = initSessionExpiry(now, insecure);

        expect(instance.check()).toBe(false);
        expect(warning.classList.contains('d-none')).toBe(true);

        clock = 3 * MINUTE;
        expect(instance.check()).toBe(true);
    });

    test('stops checking once it has spoken', () => {
        const warning = render(120);
        const instance = initSessionExpiry(now, insecure);

        clock = 200 * MINUTE;
        instance.check();

        // Re-hidden by hand: if a listener were still attached, the event below
        // would put it back up, which is the leak this guards.
        warning.classList.add('d-none');
        window.dispatchEvent(new Event('focus'));

        expect(warning.classList.contains('d-none')).toBe(true);
    });

    test('the reload button reloads the page', () => {
        render();
        const reload = vi.fn();
        vi.spyOn(window, 'location', 'get').mockReturnValue({ reload });

        initSessionExpiry(now, insecure);
        document.querySelector('[data-session-expiry-reload]').click();

        expect(reload).toHaveBeenCalled();
    });

    test('stays silent where the browser sends Sec-Fetch-Site', () => {
        // The correction that matters most here. Laravel 13 clears a same-origin
        // POST on that header alone, before tokensMatch() is reached, so over
        // HTTPS an expired sign-in page signs in perfectly well — and a warning
        // would be talking the reader out of a form that was going to work.
        const warning = render(120);
        const secure = () => true;

        expect(initSessionExpiry(now, secure)).toBeNull();

        clock = 500 * MINUTE;
        window.dispatchEvent(new Event('focus'));
        expect(warning.classList.contains('d-none')).toBe(true);
    });

    test('does nothing on a page that carries no warning', () => {
        document.body.innerHTML = '<p>no sign-in form here</p>';

        expect(initSessionExpiry(now, insecure)).toBeNull();
    });
});
