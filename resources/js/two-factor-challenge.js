import Alpine from '@alpinejs/csp';

/**
 * The sign-in challenge's one piece of state: whether the reader is entering an
 * authenticator code or a recovery code. The two fields are mutually exclusive
 * and the page posts whichever is filled.
 *
 * Registered as a named component rather than written inline as
 * `x-data="{ recovery: false }"` because the app runs Alpine's CSP build, whose
 * evaluator resolves a property or method *name* and nothing else — no object
 * literals, no expressions. That constraint is what lets the
 * Content-Security-Policy drop 'unsafe-eval'; see App\Support\ContentSecurityPolicy.
 *
 * So `x-show="!recovery"` becomes a getter and each `@click` becomes a method.
 * The focus move is the reason those are methods rather than plain assignments:
 * the field being revealed is hidden at the moment of the click, and a hidden
 * input cannot take focus, so it has to wait for Alpine to apply the change.
 */
Alpine.data('twoFactorChallenge', () => ({
    recovery: false,

    get enteringCode() {
        return ! this.recovery;
    },

    useRecoveryCode() {
        this.recovery = true;
        this.$nextTick(() => document.getElementById('recovery_code')?.focus());
    },

    useAuthenticatorCode() {
        this.recovery = false;
        this.$nextTick(() => document.getElementById('code')?.focus());
    },
}));
