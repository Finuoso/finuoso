// The balance review's behaviours: staging a suggestion, and deciding which
// rows the reader is vouching for.
//
// This page is a **submit-once form**, not an autosaving grid, and the choice is
// load-bearing rather than stylistic. money-cell.js exists for the budget
// planner and the tracking worksheet, and its own contract says "an unchanged
// cell issues no request at all" — but an unchanged cell is precisely what this
// page has to record. "I looked, and it is still right" is the answer the
// staleness signal is made of, and autosave cannot express it. Two further
// reasons, either of which would be enough on its own: a minimum payment has to
// be checked against the balance in its own row, which a per-cell save cannot
// see; and the guidance cache rule names the autosaving money grids as the very
// reason there is no write-side invalidation, so a page whose whole purpose is
// to change a guidance answer is the worst case for that trade.
//
// **Only ticked rows are saved** (BalanceReviewController::sanitized()). Every
// box starts unticked, so leaving a row alone no longer confirms it. Editing a
// row ticks it, because changing a figure is plainly vouching for it — but
// only until the reader touches that row's box by hand. After that the box is
// theirs: unticking a row they changed their mind about has to survive the
// next keystroke, or the auto-tick would argue with them.
//
// Money parsing and blur formatting are already free — .money-input is bound
// globally by money-input.js — so what is left is genuinely small.

/**
 * Copy a suggested figure into the balance field beside it.
 *
 * The button stages rather than saves, the "Use this figure" shape the
 * retirement spend worksheet already uses. That is the whole difference between
 * an offer and a commitment: the app may say what its own model implies, but a
 * figure only becomes a stored fact when the reader presses Confirm.
 */
function useSuggestion(button) {
    const row = button.closest('tr');
    const field = row?.querySelector('[data-balance-field]');

    if (!field) return;

    field.value = Number(button.dataset.suggested).toFixed(2);

    // Fire input so money-input.js, the dirty guard and the auto-tick all see
    // it — assigning .value in script raises no event of its own.
    field.dispatchEvent(new Event('input', { bubbles: true }));
    field.focus();
}

/**
 * A money field's value as a number, or the raw text when it does not parse.
 * Compared numerically so money-input.js reformatting `9000` to `9000.00` on
 * blur does not count as an edit.
 */
function amount(text) {
    const cleaned = String(text).replace(/[$,\s]/g, '');
    const value = Number(cleaned);

    return cleaned !== '' && Number.isFinite(value) ? value : cleaned;
}

/** Whether any field in the row differs from what the page rendered into it. */
function rowEdited(row) {
    return [...row.querySelectorAll('input:not([type="checkbox"])')]
        .some((input) => amount(input.value) !== amount(input.defaultValue));
}

export function initBalanceReview(root = document) {
    const form = root.querySelector('#balanceReviewForm');

    if (!form) return;

    const submit = form.querySelector('[data-confirm-submit]');

    // Each table's select-all reflects its rows, and the one submit button is
    // usable only while something anywhere on the page is ticked — the client
    // half of the controller's "Nothing was confirmed" answer.
    function sync() {
        form.querySelectorAll('[data-confirm-table]').forEach((table) => {
            const all = table.querySelector('[data-confirm-all]');
            const rows = [...table.querySelectorAll('[data-confirm-row]')];
            const ticked = rows.filter((box) => box.checked).length;

            if (!all) return;

            all.checked = rows.length > 0 && ticked === rows.length;
            all.indeterminate = ticked > 0 && ticked < rows.length;
        });

        if (submit) {
            submit.disabled = !form.querySelector('[data-confirm-row]:checked');
        }
    }

    form.addEventListener('click', (event) => {
        const button = event.target.closest('[data-use-suggestion]');

        if (button) useSuggestion(button);
    });

    // A review half-done and navigated away from is a chore the reader will
    // have to start over, which is the friction this whole page exists to
    // remove. Disarmed on submit, or saving would prompt on the way out.
    let dirty = false;

    form.addEventListener('input', (event) => {
        if (event.target.matches('[type="checkbox"]')) return;

        dirty = true;

        const row = event.target.closest('tr');
        const box = row?.querySelector('[data-confirm-row]');

        // Script writes to .checked raise no change event, so this never marks
        // the box as the reader's own.
        if (box && box.dataset.confirmManual === undefined) {
            box.checked = rowEdited(row);
            sync();
        }
    });

    // `change` fires only for the reader's own clicks, never for the writes
    // above, which is what lets it mark a box as theirs.
    form.addEventListener('change', (event) => {
        const target = event.target;

        if (target.matches('[data-confirm-row]')) {
            target.dataset.confirmManual = '';
        } else if (target.matches('[data-confirm-all]')) {
            target.closest('[data-confirm-table]')
                ?.querySelectorAll('[data-confirm-row]')
                .forEach((box) => {
                    box.checked = target.checked;
                    box.dataset.confirmManual = '';
                });
        } else {
            return;
        }

        dirty = true;
        sync();
    });

    form.addEventListener('submit', () => {
        dirty = false;
    });

    sync();

    // `form.isConnected` rather than `dirty` alone: this binds to window, and a
    // form that has since left the document — a re-render, or a second init on
    // a page that swapped its content — must not speak for a page it is no
    // longer part of.
    window.addEventListener('beforeunload', (event) => {
        if (!dirty || !form.isConnected) return;

        event.preventDefault();
        event.returnValue = '';
    });
}
