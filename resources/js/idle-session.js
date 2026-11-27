// The idle-session warning for every authenticated page — a sibling to
// resources/js/session-expiry.js, not an extension of it. That module warns
// about a stale *CSRF token* and disarms itself over HTTPS, because Laravel
// 13 skips token comparison there entirely (see its header comment) — a
// login-page-specific quirk. An idle *session* timing out is exactly as real
// over HTTPS as over HTTP, so this module arms unconditionally and never
// consults isSecureContext.
//
// It renders no markup of its own. Bootstrap has no stacked modals (see the
// confirm-handoff rule in docs/frontend-rules.md), so a warning that might need
// to appear while the user has, say, the add-debt modal open cannot be a
// second bootstrap.Modal — it is built as a persistent toast instead
// (autohide: false), the same #toastContainer resources/js/toast.js already
// uses, which has no backdrop and does not steal focus.
//
// Two clocks worth telling apart: `warnAt`, when the toast appears, and
// `killAt`, the real (approximated) deadline. Both are measured from a
// `loadedAt` timestamp taken at init, the same wall-clock-not-timer
// reasoning as session-expiry.js — a background tab throttles setTimeout,
// so elapsed time is read from the clock, not accumulated by one.
//
// "Stay signed in" and the T-0 check-if-ignored path are the same call:
// touchSession() either re-arms (the server confirms the session is alive)
// or kicks (it does not) — the server's clock is the only one that matters,
// this module's `killAt` is only ever a guess at when to go ask.

const MINUTE = 60 * 1000;
const WARN_MARGIN = 5 * MINUTE;
const MODAL_TOUCH_INTERVAL = 3 * MINUTE;

async function defaultKeepAlive() {
    const response = await fetch('/session/keep-alive', {
        method: 'POST',
        headers: {
            'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]')?.content ?? '',
            'Accept': 'application/json',
        },
    });
    return response.ok;
}

function formatCountdown(ms) {
    const totalSeconds = Math.max(0, Math.ceil(ms / 1000));
    const minutes = Math.floor(totalSeconds / 60);
    const seconds = totalSeconds % 60;
    return `${minutes}:${String(seconds).padStart(2, '0')}`;
}

/**
 * @param {() => number} now Injected so tests can drive the clock — see
 *   session-expiry.js for why a real fake-timer setup cannot help here.
 * @param {() => Promise<boolean>} keepAlive Injected so tests can simulate a
 *   live (true) or dead (false) session without a network call.
 */
export function initIdleSession(now = () => Date.now(), keepAlive = defaultKeepAlive) {
    const config = document.getElementById('idleSessionConfig');
    if (!config) return null;

    // Suppressed for a remember-me browser: expiry is not a sign-out for
    // them (the recaller cookie silently re-authenticates), so warning or
    // kicking would be strictly worse than doing nothing. See the component.
    if (config.dataset.armed !== '1') return null;

    const lifetime = Number(config.dataset.lifetimeMinutes) * MINUTE;
    if (!Number.isFinite(lifetime) || lifetime <= 0) return null;

    let loadedAt = now();
    let killAt = loadedAt + lifetime;
    // Never warn before half the window has passed — the same floor
    // session-expiry.js applies, so a deliberately short lifetime (a test,
    // a hardened deployment) cannot put the warning in the past.
    let warnAt = Math.max(killAt - WARN_MARGIN, loadedAt + lifetime / 2);

    let warned = false;
    let toastEl = null;
    let toast = null;
    let countdownTimer = null;
    let lastModalTouchAt = -Infinity;
    const openModalForms = new Set();

    function kick() {
        window.location.assign('/login?reason=idle-timeout');
    }

    function reArm() {
        loadedAt = now();
        killAt = loadedAt + lifetime;
        warnAt = Math.max(killAt - WARN_MARGIN, loadedAt + lifetime / 2);
        warned = false;
        hideToast();
    }

    async function touchSession() {
        const alive = await keepAlive();
        if (alive) {
            reArm();
        } else {
            kick();
        }
        return alive;
    }

    function hideToast() {
        clearInterval(countdownTimer);
        countdownTimer = null;
        if (toast) toast.hide();
    }

    function repaintCountdown() {
        const span = toastEl?.querySelector('[data-idle-countdown]');
        if (span) span.textContent = formatCountdown(killAt - now());
    }

    function showToastWarning() {
        const root = document.getElementById('toastContainer');
        if (!root) return;

        toastEl = document.createElement('div');
        toastEl.className = 'toast align-items-center border-0 text-bg-warning';
        toastEl.setAttribute('role', 'alert');
        toastEl.setAttribute('aria-live', 'assertive');
        toastEl.setAttribute('aria-atomic', 'true');
        toastEl.innerHTML = `
            <div class="d-flex">
                <div class="toast-body">
                    <p class="mb-2">
                        Still there? You will be signed out in
                        <span data-idle-countdown>${formatCountdown(killAt - now())}</span>
                        due to inactivity.
                    </p>
                    <button type="button" class="btn btn-sm btn-warning me-2" data-idle-stay>Stay signed in</button>
                    <button type="button" class="btn btn-sm btn-outline-dark" data-idle-signout>Sign out now</button>
                </div>
            </div>
        `;
        root.appendChild(toastEl);

        toastEl.querySelector('[data-idle-stay]').addEventListener('click', () => {
            touchSession();
        });
        toastEl.querySelector('[data-idle-signout]').addEventListener('click', () => {
            config.querySelector('form').submit();
        });
        toastEl.addEventListener('hidden.bs.toast', () => {
            toastEl?.remove();
            toastEl = null;
            toast = null;
        });

        toast = new window.bootstrap.Toast(toastEl, { autohide: false });
        toast.show();
        countdownTimer = setInterval(repaintCountdown, 1000);
    }

    function check() {
        if (document.visibilityState === 'hidden') return;

        if (!warned && now() >= warnAt) {
            warned = true;
            showToastWarning();
            return;
        }

        // The warning has been up a while and was ignored — do not assume
        // the session is actually dead, ask. Something else (another tab,
        // the throttled modal-typing touch below) may have kept it alive.
        if (warned && now() >= killAt) {
            touchSession();
        }
    }

    // Modal forms (resources/js/modal-form.js) only save on submit, so
    // someone filling one in for a long stretch gets no server-side clock
    // reset until they do. Keystrokes there count as activity too, via a
    // real (throttled, not per-keystroke) touch — a purely client-side
    // delay would let the displayed deadline drift from the server's real
    // one, and modal-form.js's own 401/419 handling on submit is already
    // unconditionally fatal to whatever was typed.
    document.addEventListener('show.bs.modal', (e) => {
        e.target.querySelectorAll('form[data-modal-form]').forEach((f) => openModalForms.add(f));
    });
    document.addEventListener('hidden.bs.modal', (e) => {
        e.target.querySelectorAll('form[data-modal-form]').forEach((f) => openModalForms.delete(f));
    });

    function onModalActivity(e) {
        const form = e.target.closest('form[data-modal-form]');
        if (!form || !openModalForms.has(form)) return;
        if (now() - lastModalTouchAt < MODAL_TOUCH_INTERVAL) return;
        lastModalTouchAt = now();
        touchSession();
    }
    document.addEventListener('input', onModalActivity);
    document.addEventListener('change', onModalActivity);

    window.addEventListener('pageshow', check);
    window.addEventListener('focus', check);
    document.addEventListener('visibilitychange', check);
    const timer = setInterval(check, MINUTE);

    function stop() {
        clearInterval(timer);
        window.removeEventListener('pageshow', check);
        window.removeEventListener('focus', check);
        document.removeEventListener('visibilitychange', check);
        document.removeEventListener('input', onModalActivity);
        document.removeEventListener('change', onModalActivity);
    }

    return { check, stop, touchSession };
}
