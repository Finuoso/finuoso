// The next-year budget wizard's one piece of behaviour: typing a figure into a
// line's "my own figure" box picks that line's own-figure radio, so the number
// the reader just typed is the one written rather than silently ignored because
// the radio was still on the budget. Delegated from document (guidance.js's
// convention); the box names its radio's id in data-plan-own. Without
// JavaScript the reader ticks the radio themselves, and nothing else changes.

/** Wired once from app.js. */
export function initBudgetPlan() {
    document.addEventListener('input', (e) => {
        const box = e.target.closest?.('[data-plan-own]');
        if (!box || box.value.trim() === '') return;

        const radio = document.getElementById(box.dataset.planOwn);
        if (radio) radio.checked = true;
    });
}
