// The next-year budget wizard's one piece of behaviour: typing a figure into a
// line's "my own figure" box picks that line's own-figure radio, so the number
// the reader just typed is the one written rather than silently ignored because
// the radio was still on the budget. Delegated from document (guidance.js's
// convention); the box names its radio's id in data-plan-own. Without
// JavaScript the reader ticks the radio themselves, and nothing else changes.
//
// The second piece is the section shortcuts: "Use every suggestion" and "Keep
// every budget" tick that radio on every line of the form that has one. Lines
// without a suggestion, and lines carried with their items (which have no
// radios), are left alone. The shortcuts render hidden and are shown here, so a
// page without this script never offers a button that does nothing.

/** Wired once from app.js. */
export function initBudgetPlan() {
    document.addEventListener('input', (e) => {
        const box = e.target.closest?.('[data-plan-own]');
        if (!box || box.value.trim() === '') return;

        const radio = document.getElementById(box.dataset.planOwn);
        if (radio) radio.checked = true;
    });

    document.addEventListener('click', (e) => {
        const button = e.target.closest?.('[data-plan-all]');
        if (!button) return;

        const form = button.closest('form') ?? document;
        form.querySelectorAll('[data-plan-line]').forEach((line) => {
            const radio = line.querySelector(`input[type="radio"][value="${button.dataset.planAll}"]`);
            if (radio) radio.checked = true;
        });
    });

    showShortcuts();
}

/** Exported for the test, which renders after app.js would have run. */
export function showShortcuts() {
    document.querySelectorAll('[data-plan-all-group]').forEach((group) => {
        group.hidden = false;
    });
}
