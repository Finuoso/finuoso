// Bootstrap 5.3 color modes. The preference is one of 'system' | 'light' | 'dark'
// and lives on the user's account (Settings → Appearance), rendered onto <html> as
// data-theme-pref by partials/theme-boot.blade.php. localStorage is only a mirror,
// so the anti-flash script can paint correctly for guests and cached pages — keep
// its resolution order in sync with this file.
import { apiFetch } from './api';

const STORAGE_KEY = 'finuoso-theme';

const preference = () => document.documentElement.dataset.themePref || 'system';
const systemTheme = () => window.matchMedia('(prefers-color-scheme: dark)').matches ? 'dark' : 'light';
const resolve = (pref) => (pref === 'system' ? systemTheme() : pref);

function paint(theme) {
    document.documentElement.setAttribute('data-bs-theme', theme);

    const button = document.getElementById('theme-toggle');
    if (!button) {
        return;
    }

    const dark = theme === 'dark';
    button.querySelector('.theme-icon-moon').classList.toggle('d-none', dark);
    button.querySelector('.theme-icon-sun').classList.toggle('d-none', !dark);

    const label = dark ? 'Switch to light mode' : 'Switch to dark mode';
    button.setAttribute('aria-label', label);
    button.setAttribute('title', label);
}

/** Apply a preference locally without saving it — the settings page's live preview. */
export function applyThemePreference(pref) {
    document.documentElement.dataset.themePref = pref;
    localStorage.setItem(STORAGE_KEY, pref);
    paint(resolve(pref));
}

export function initTheme() {
    paint(resolve(preference()));

    const button = document.getElementById('theme-toggle');

    button?.addEventListener('click', () => {
        // Two-state button: it can only express light or dark, so clicking while on
        // 'system' commits to the opposite of whatever the OS is showing right now.
        // 'system' stays reachable from Settings → Appearance.
        const next = resolve(preference()) === 'dark' ? 'light' : 'dark';
        applyThemePreference(next);

        // Absent on the guest layout, where there is no account to save to.
        if (button.dataset.saveUrl) {
            apiFetch(button.dataset.saveUrl, {
                method: 'PUT',
                body: { theme: next },
            }).catch(() => window.showToast?.('Could not save your color mode.'));
        }
    });

    window.matchMedia('(prefers-color-scheme: dark)').addEventListener('change', () => {
        if (preference() === 'system') {
            paint(systemTheme());
        }
    });
}
