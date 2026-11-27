// Per-view display toggles — the browser half of App\Support\ViewPreference.
//
// The value is server-rendered onto the page (a class on the grid, a selected
// option), so there is no flash and no before-paint script: this module only has
// to carry a *change* back. That is the whole reason these live on the user
// rather than in localStorage, unlike <x-grid-zoom>.
//
// Markup contract, all on the control itself:
//   data-view-pref         registry key, e.g. "budget.show_groups"
//   data-view-pref-target  CSS selector of the element carrying the class
//   data-view-pref-class   class present on that target exactly when the value is
//                          true — so CSS keys off `.x` or `:not(.x)` and never
//                          needs an inverted second name
//   data-view-pref-value   JSON literal to send instead of reading the control.
//                          What lets a radio *group* drive one boolean key: each
//                          button states the value it means, since a radio has no
//                          checked/unchecked of its own to read
//   data-view-pref-reload  reload after saving, for a toggle the server renders
//                          rather than one CSS can express
//
// A control with no target/class saves only; the page's own script owns whatever
// repaint follows (the Budget Planner's amount unit reconverts every figure).

import { apiFetch } from './api';

// One static route for every key, so it is written here rather than repeated as a
// data-save-url on each control (routes/web.php, settings.view-preference.update).
const URL = '/settings/view-preference';

/** Wired once from app.js; delegated, so markup arriving later still works. */
export function initViewPrefs() {
    document.addEventListener('change', handleChange);
}

async function handleChange(e) {
    const control = e.target.closest('[data-view-pref]');
    if (!control) return;

    const key = control.dataset.viewPref;
    const value = valueOf(control);

    apply(control, value);

    try {
        await apiFetch(URL, { method: 'PUT', body: { key, value } });
    } catch (err) {
        // Best-effort, the color-mode toggle's precedent: the view has already
        // changed and undoing it under the user would be worse than saying so.
        window.showToast?.(err.message || 'Could not save that view setting.', { variant: 'danger' });
        return;
    }

    if ('viewPrefReload' in control.dataset) window.location.reload();
}

function valueOf(control) {
    if ('viewPrefValue' in control.dataset) return JSON.parse(control.dataset.viewPrefValue);
    if (control.type === 'checkbox') return control.checked;

    return control.value;
}

function apply(control, value) {
    const { viewPrefTarget: selector, viewPrefClass: className } = control.dataset;
    if (!selector || !className) return;

    document.querySelector(selector)?.classList.toggle(className, value === true);
}
