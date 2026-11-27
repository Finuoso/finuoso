// The entry for layouts/guest.blade.php — every page a signed-out visitor can
// reach: sign-in, 2FA challenge, password reset, invite acceptance, the legal
// documents and a guest's 429. It carries only what those pages use; app.js is
// the whole application and is loaded only once someone has signed in. A guest
// page that needs more imports it here, it never goes back to app.js — see the
// guest bundle rule in docs/frontend-rules.md for why (a scanner reading the
// sign-in page's window globals was reading the entire app's feature list).
import * as bootstrap from 'bootstrap';
import Alpine from '@alpinejs/csp';
import { initTheme } from './theme';
import { initModalScrollLock } from './modal-scroll-lock';
import { initSessionExpiry } from './session-expiry';
import { passkeysSupported, loginWithPasskey } from './passkeys';
import './two-factor-challenge';

// data-bs-* markup (page-expired's dismissable alert) is wired by Bootstrap's
// own import; the global is for the same inline-script reason as app.js's.
window.bootstrap = bootstrap;
// Sign-in and invite acceptance drive the ceremony from inline blocks. No
// `register` here: enrolling a passkey is a Security-tab action, signed in.
window.passkeys = { supported: passkeysSupported, login: loginWithPasskey };

initModalScrollLock();
// Guarded on the sign-in page's own warning element; see app.js.
initSessionExpiry();

// The CSP build, for the reason recorded in app.js; two-factor-challenge.js
// registers its component on import, so start() comes after it.
window.Alpine = Alpine;
Alpine.start();

if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', initTheme);
} else {
    initTheme();
}
