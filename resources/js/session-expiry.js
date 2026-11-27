// Warns that a sign-in page has sat long enough for its CSRF token to have died,
// *before* the reader spends a password on a form that can no longer accept it.
// The 419 itself is caught server-side (the 419 handler in bootstrap/app.php), so
// this is the courtesy half, not the safety half — which is why it never disables
// the form. If the clock here is wrong in the pessimistic direction, the worst
// outcome is an unnecessary warning over a form that still works; blocking
// submission on the same bad guess would be a real failure.
//
// Four things are load-bearing, and the first one decides whether the other three
// ever run.
//
// Elapsed time is measured against a timestamp taken when this module ran, never
// counted by a setTimeout. Browsers throttle timers in background tabs to once a
// minute and often far worse, and a forgotten login page is *always* a background
// tab — the one condition this exists to detect is the one condition under which
// a timer cannot be trusted to have fired. The interval below is a backstop for a
// tab left visible, not the mechanism.
//
// It must survive the bfcache. A back-navigation restores the DOM without
// re-running a line of script, so `loadedAt` still holds the original load time —
// correct, and the reason `pageshow` is listened to rather than only `load`.
//
// The deadline is pulled in from the true one by a margin, so someone who starts
// typing right at the boundary is not submitting a form that expired mid-password.

// Laravel 13 does not always reach the token. PreventRequestForgery clears a
// request on `Sec-Fetch-Site: same-origin` *before* tokensMatch() is consulted, so
// wherever the browser sends that header an expired sign-in page still signs in
// perfectly well and this warning would be a lie — it would talk someone out of a
// form that was going to work.
//
// Browsers attach the Sec-Fetch-* headers only for potentially-trustworthy
// origins, which is what `isSecureContext` reports: true over HTTPS and on
// localhost, false for the plain-http LAN hostname this app is browsed by in dev.
// So the warning arms itself exactly where the token is actually load-bearing.
// Verified both ways against this app: over http://localhost an expired page goes
// straight through to Fortify, over http://<lan-ip> the same page is rejected.
// The happy consequence is that this disarms itself the day LAN HTTPS lands.

const MINUTE = 60 * 1000;

const MARGIN = 5 * MINUTE;

/**
 * @param {() => number} now Injected so the tests can drive the clock; a real
 *   fake-timer setup cannot help here, since the whole point is that the elapsed
 *   time is read from the wall clock rather than accumulated by a timer.
 * @param {() => boolean} isSecure Injected for the same reason — jsdom reports a
 *   fixed `isSecureContext` and both answers have to be covered.
 */
export function initSessionExpiry(now = () => Date.now(), isSecure = () => window.isSecureContext) {
    const warning = document.getElementById('sessionExpiryWarning');
    if (!warning) return null;

    if (isSecure()) return null;

    const lifetime = Number(warning.dataset.lifetimeMinutes) * MINUTE;
    if (!Number.isFinite(lifetime) || lifetime <= 0) return null;

    const loadedAt = now();

    // Never warn before half the window has passed. A deliberately short lifetime
    // — a test, a hardened deployment — would otherwise put the deadline in the
    // past and render the page pre-expired the moment it loaded.
    const deadline = loadedAt + Math.max(lifetime - MARGIN, lifetime / 2);

    let timer = null;

    const stop = () => {
        clearInterval(timer);
        window.removeEventListener('pageshow', check);
        window.removeEventListener('focus', check);
        document.removeEventListener('visibilitychange', check);
    };

    function check() {
        // A hidden tab tells us nothing a visible one will not tell us a moment
        // later, and showing the alert underneath is how it goes unread.
        if (document.visibilityState === 'hidden') return false;
        if (now() < deadline) return false;

        warning.classList.remove('d-none');
        stop();
        return true;
    }

    warning.querySelector('[data-session-expiry-reload]')
        ?.addEventListener('click', () => window.location.reload());

    window.addEventListener('pageshow', check);
    window.addEventListener('focus', check);
    document.addEventListener('visibilitychange', check);
    timer = setInterval(check, MINUTE);

    return { check, stop, deadline };
}
