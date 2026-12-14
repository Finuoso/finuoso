// Autosaving currency cells — the debounce → save → toast loop that the
// tracking worksheet and the budget planner both run on. Owning it here rather
// than copying it per page keeps four behaviors consistent that are easy to
// get subtly wrong: a pending save is flushed on blur (a debounce alone loses an
// edit made just before navigating away), a rejected request is reported instead
// of quietly reading as saved, an unchanged cell issues no request at all, and
// one cell never has two saves on the wire at once.
//
// The caller supplies the request itself; this module only decides *when* to
// send and what the cell should look like while it happens.
//
// What the toast is allowed to claim is the fourth: it speaks for the **save**
// alone. A throw in the caller's repaint is logged and the save still reports
// success (the data landed), and a genuine rejection reports failure and now says
// why. Both directions of that used to be wrong, in opposite ways.

import { record, registerCell, saveFinished, saveStarted } from './cell-history';
import { cleanMoneyValue } from './money-input';
import { createAutosaveIndicator } from './toast';

/**
 * @param {object}   options
 * @param {Function} options.save      (input, amount|null) => Promise<any>. `amount` is null
 *                                     only when blank === 'null'.
 * @param {Function} [options.onResult] (input, data) => void — repaint from the response. A
 *                                     value it writes into a cell that still has focus is
 *                                     undone: the reader is still typing there.
 * @param {'revert'|'null'} [options.blank] What an emptied cell means: restore the last saved
 *                                     value and send nothing, or send null (delete).
 * @param {number}   [options.delay]   Debounce in ms.
 * @param {number}   [options.decimals] Places a cell is formatted to: 2 for money, 0 for the
 *                                     whole-number count cells on the health care estimate,
 *                                     which also refuse a sign or a decimal point as typed.
 * @param {boolean}  [options.history] Take part in the page's Ctrl+Z / Ctrl+Shift+Z history
 *                                     (resources/js/cell-history.js).
 * @param {Function} [options.refuseUndo] (input, value) => string|null — a message refuses an
 *                                     undo or redo that would write `value` into this cell.
 */
export function createMoneyCells({
    save, onResult, blank = 'revert', delay = 800, decimals = 2, history = false, refuseUndo,
} = {}) {
    const clean = decimals === 0 ? (raw) => raw.replace(/[^\d]/g, '') : cleanMoneyValue;

    const indicator = createAutosaveIndicator();

    // The indicator reports on the *save*, never on the repaint. By the time this
    // runs the write has already succeeded, so a bug in the caller's callback must
    // not come back as "your change was not applied" — it was, and saying otherwise
    // invites the user to retype data that is already stored. The page may now show
    // a stale derived figure (a section total, a variance tint) until a reload; the
    // console carries the reason, which is the half that used to be missing.
    //
    // A reader still in the cell owns its text. The debounce fires mid-entry, so a
    // pause after "8" saves 8, and the worksheet's repaint wrote the server's "8.00"
    // back into the focused box; the next digit made "8.000", which cleanMoneyValue
    // clamps to two decimals, so every digit typed after was eaten. The rest of the
    // repaint (totals, tints, the note button) still runs; only the box's own text
    // and caret are put back. `saved` already holds the sent value, so the restored
    // text is the baseline, and blur formats it. A read-only cell is exempt: the
    // planner rewrites a row turned itemized on purpose.
    function repaint(input, data) {
        const editing = input === document.activeElement && !input.readOnly;
        const typed = input.value;
        const { selectionStart, selectionEnd } = input;
        try {
            onResult?.(input, data);
        } catch (e) {
            console.error('money-cell: repaint after a successful save failed', e);
        }
        if (editing && input.value !== typed) {
            input.value = typed;
            try {
                input.setSelectionRange(selectionStart, selectionEnd);
            } catch {
                // Not a text-like input; there is no caret to put back.
            }
        }
    }

    function attach(input) {
        if (input.dataset.moneyCell === '1') return;
        input.dataset.moneyCell = '1';

        let timer = null;
        // The last value the server is known to hold. Everything — the
        // no-op check, Escape, and the blank-revert rule — is measured
        // against this rather than against the DOM's initial value.
        let saved = input.value.trim();
        // The save currently on the wire, and the value it is writing. `saved`
        // cannot stand in for these: it only moves once the response lands, so
        // for the whole round trip it still reads as the *old* value and the
        // no-op check above waves a re-entry straight through.
        let inFlight = null;
        let inFlightValue = null;
        // A newer value committed while that save was on the wire. It waits its
        // turn rather than going out beside it — two concurrent writes land in
        // whichever order the network likes, and the older one could win — and it
        // is held as a *value*, never re-read from the box when its turn comes,
        // because by then a repaint may own the box. The newest commit replaces
        // an older queued one: only the last value the reader settled on matters.
        let queued = null;

        const cancel = () => clearTimeout(timer);

        // The request itself. Reports failure rather than rethrowing — the
        // indicator is the report — so awaiting it below can never reject. It
        // resolves to whether the save landed, which only the history reads.
        //
        // `origin` is 'edit' for anything the reader typed (or a page committed,
        // like an accepted ghost) and 'history' for an undo or redo, which must
        // not record itself — cell-history moves that entry between its stacks.
        const send = async (raw, origin = 'edit') => {
            const before = saved;
            indicator.begin();
            if (history) saveStarted();
            let failed = false;
            try {
                const data = await save(input, raw === '' ? null : parseFloat(raw));
                // Baseline is what was *sent*, not what the input holds now: the
                // user may have kept typing, and onResult may deliberately leave a
                // focused input alone rather than overwrite it mid-edit. Stored
                // formatted, since it is also what a revert puts back on screen.
                saved = raw === '' ? '' : parseFloat(raw).toFixed(decimals);
                // A response a queued value is about to supersede is not painted:
                // the planner's repaint writes an unfocused box and rebases it, so
                // it would put the stale value on screen (and the queued one's own
                // response repaints every derived figure a moment later anyway).
                if (queued === null) repaint(input, data);
                // After the repaint, so a rebase there (the planner shows a saved
                // 0 as an empty box) is what the entry records as the "after".
                if (history && origin === 'edit') remember(before, saved);
            } catch (e) {
                failed = true;
                input.classList.add('is-invalid');
                // The only record of *why* a save failed. This was discarded
                // entirely before, which is what left a one-off failure with
                // nothing to look at afterwards.
                console.error('money-cell: save failed', e);
            } finally {
                indicator.end({ failed });
                if (history) saveFinished();
                inFlight = null;
                inFlightValue = null;
            }

            // Its turn. Sent whether or not this save failed — the queued value is
            // the reader's latest intent and a failed older write is no reason to
            // drop it — unless it is what the server already holds (`saved` has
            // not moved on a failure, so that comparison is right either way).
            if (queued !== null) {
                const next = queued;
                queued = null;
                if (!unchanged(next, saved)) {
                    input.classList.remove('is-invalid');
                    inFlightValue = next;
                    inFlight = send(next);

                    return inFlight;
                }
            }

            return !failed;
        };

        // Undo history is a convenience layered on a save that has already
        // landed, so nothing in it may reach the save's own report.
        const remember = (before, after) => {
            try {
                if (unchanged(before, after)) return;
                // A revert-policy cell cannot send a blank, so it cannot go back to one.
                if (blank === 'revert' && (before === '' || after === '')) return;
                record({
                    input,
                    before,
                    after,
                    label: input.getAttribute('aria-label') || 'that cell',
                    holds: (value) => unchanged(saved, value),
                    apply,
                    refuse: refuseUndo,
                });
            } catch (e) {
                console.error('money-cell: could not record undo history', e);
            }
        };

        // Write a value from the history: what an edit would have sent, minus
        // the debounce, the no-op check and the recording.
        const apply = (value) => {
            cancel();
            input.value = value;
            input.classList.remove('is-invalid');
            inFlightValue = value;
            inFlight = send(value, 'history');

            return inFlight;
        };

        const commit = async () => {
            cancel();
            if (input.readOnly || input.disabled) return;

            const raw = input.value.trim();

            // A save is on the wire: what matters is the value the server will
            // hold once everything already sent or queued has landed, not `saved`.
            // Retyping the old value is then a real change (it cancels the queued
            // one, or queues a write back), not a no-op.
            if (inFlight) return enqueue(raw);

            if (unchanged(raw, saved)) return;

            // Re-entering mid-flight is the normal case, not an edge one, and
            // it is why Enter used to save twice: it commits and then moves
            // focus, moving focus fires blur, and blur commits again — all
            // before the first response lands, so `saved` was still the old
            // value and the check above let the second one through. Two
            // identical writes then raced each other; in dev they also raced
            // for SQLite's single writer, and the loser came back a 500 that
            // toasted "not saved" over data that had in fact saved.
            //
            // That same-value case is handled by enqueue() above, which returns
            // the save already on the wire. A genuinely *newer* value is queued
            // there too, as a value: the obvious alternative — await the first
            // save, then re-read the box — is wrong, because a repaint owns that
            // box while the cell is unfocused and has already overwritten it with
            // the value that just landed, so the newer edit read as a no-op and
            // was dropped. That was written, measured losing the edit, and reverted.
            if (raw === '') {
                if (blank === 'revert') {
                    input.value = saved;
                    input.classList.remove('is-invalid');
                    return;
                }
            } else if (isNaN(parseFloat(raw))) {
                input.classList.add('is-invalid');
                return;
            }

            input.classList.remove('is-invalid');
            inFlightValue = raw;
            inFlight = send(raw);

            return inFlight;
        };

        // commit() while a save is on the wire. The same validation a commit
        // applies, then the value waits in `queued` for send() to drain.
        const enqueue = (raw) => {
            const pending = queued ?? inFlightValue;
            if (unchanged(raw, pending)) return inFlight;

            if (raw === '' && blank === 'revert') {
                input.value = pending;
                input.classList.remove('is-invalid');
                return inFlight;
            }
            if (raw !== '' && isNaN(parseFloat(raw))) {
                input.classList.add('is-invalid');
                return inFlight;
            }

            input.classList.remove('is-invalid');
            // Back to what the wire is already writing: nothing more to send.
            queued = unchanged(raw, inFlightValue) ? null : raw;

            return inFlight;
        };

        const format = () => {
            const value = parseFloat(input.value);
            if (!isNaN(value)) input.value = value.toFixed(decimals);
        };

        // A cell holding an unsaved edit keeps Ctrl+Z for the browser's own
        // text undo; Escape is this module's way back from one.
        if (history) registerCell(input, { dirty: () => !unchanged(input.value.trim(), saved) });

        input.addEventListener('input', () => {
            input.value = clean(input.value);
            cancel();
            timer = setTimeout(commit, delay);
        });

        // Format first, then commit: "480" typed over a saved "480.00" is not a
        // change, and comparing the formatted value is what makes that visible.
        input.addEventListener('blur', () => {
            format();
            commit();
        });

        input.addEventListener('keydown', (e) => {
            if (e.key === 'Enter') {
                e.preventDefault();
                format();
                commit();
                focusSibling(input, 1);
            } else if (e.key === 'Escape') {
                e.preventDefault();
                cancel();
                input.value = saved;
                input.classList.remove('is-invalid');
            }
        });

        return {
            // Adopt a value the page set programmatically (an accepted ghost, a
            // server repaint) without treating it as an unsaved edit.
            rebase(value) {
                saved = value ?? input.value.trim();
            },
            commit,
        };
    }

    return {
        attach,
        attachAll(inputs) {
            return [...inputs].map(attach);
        },
        // Exposed so a page can fold non-currency autosaves (an item's name, a
        // note) into the same "Saving…/All changes saved" toast.
        indicator,
    };
}

// "480" typed over a saved "480.00" is not a change. Compare numerically when
// both sides are numbers so formatting differences never cost a request.
function unchanged(raw, saved) {
    if (raw === saved) return true;
    if (raw === '' || saved === '') return false;
    const a = parseFloat(raw);
    const b = parseFloat(saved);

    return !isNaN(a) && !isNaN(b) && a === b;
}

// Enter moves to the next cell within the same grid or dialog — never out of an
// open modal and into the table behind it.
function focusSibling(input, direction) {
    const scope = input.closest('table, .modal-body') ?? document;
    const cells = [...scope.querySelectorAll('[data-money-cell="1"]')]
        .filter((el) => !el.disabled && !el.readOnly && el.offsetParent !== null);
    const next = cells[cells.indexOf(input) + direction];
    next?.focus();
    next?.select();
}
