// Passkey (WebAuthn) helpers wrapping @laravel/passkeys, which drives the
// ceremonies against the routes that package registers itself (/user/passkeys
// and /passkeys/login) — there are no app-side ceremony controllers. Buttons
// that call these must be hidden when passkeysSupported() is false: WebAuthn
// only works in a secure context (https, or plain-http localhost).
import { Passkeys } from '@laravel/passkeys';

export function passkeysSupported() {
    return window.isSecureContext && Passkeys.isSupported();
}

/**
 * Register a passkey for the signed-in user (security settings page).
 *
 * The package requires a name; the field is optional in our UI, so fall back to
 * something recognisable in an authenticator's credential list rather than
 * sending an empty string.
 */
export async function registerPasskey(alias = null) {
    await Passkeys.register({ name: alias?.trim() || 'Passkey' });
}

/**
 * Sign in with a discoverable passkey (login page).
 *
 * Resolves to the path the server wants us to land on. Unlike the old 204/422
 * ceremony this returns `{ redirect }` on success, and the caller is responsible
 * for following it — failures throw, so there is no success flag to check.
 */
export async function loginWithPasskey() {
    const { redirect } = await Passkeys.verify();

    return redirect || '/';
}
