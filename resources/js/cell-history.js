// Undo / redo for autosaving cells — Ctrl+Z (⌘Z) and Ctrl+Shift+Z (⌘⇧Z, or
// Ctrl+Y). One history per page, shared by every createMoneyCells instance that
// opts in, so a page with two instances still has one listener and one order.
//
// It stores nothing anywhere: an entry is a cell plus the two values either side
// of one save, held in memory until the page goes away. Undoing is *saving the
// earlier value* through the cell's own `save`, so the server, the repaint and
// the autosave toast all take exactly the path an ordinary edit takes, and a
// failed undo looks and behaves exactly like a failed edit.
//
// What keeps it safe is refusing rather than guessing:
//   - an entry applies only while the cell still holds the value that entry left
//     it at. Anything else having moved it (a repaint, a unit toggle, a row that
//     became itemized) drops the entry with a toast; it never skips silently to
//     an older one, which would undo something the reader was not looking at;
//   - one step at a time, and none while a tracked save is still on the wire —
//     Enter followed at once by Ctrl+Z must not undo the edit *before* it;
//   - the browser's own text undo is left alone wherever it means something: any
//     other editable field, a cell holding an unsaved edit, an open modal.

import { showToast } from './toast';

const LIMIT = 100;

let undoStack = [];
let redoStack = [];
// Cells taking part, for the "is this focused cell holding an unsaved edit?"
// question. Weak so a row removed from the page is not kept alive by it.
let cells = new WeakMap();
let saving = 0;
let busy = false;
let installed = false;

/**
 * Register a cell so the key handler knows it, and install the listener once.
 *
 * @param {HTMLInputElement} input
 * @param {{ dirty: () => boolean }} state
 */
export function registerCell(input, state) {
    cells.set(input, state);
    if (!installed) {
        document.addEventListener('keydown', onKeydown);
        installed = true;
    }
}

/**
 * A save that succeeded as an ordinary edit. A new edit forks history, so redo
 * is emptied — the same rule every editor follows.
 *
 * @param {{ input: HTMLInputElement, before: string, after: string, label: string,
 *           holds: (value: string) => boolean, apply: (value: string) => Promise<boolean>,
 *           refuse?: (input: HTMLInputElement, value: string) => string|null }} entry
 */
export function record(entry) {
    undoStack.push(entry);
    if (undoStack.length > LIMIT) undoStack.shift();
    redoStack = [];
}

/** Bracket every tracked save, so a keypress can wait out the wire. */
export function saveStarted() {
    saving++;
}

export function saveFinished() {
    saving = Math.max(0, saving - 1);
}

/** Tests only: forget everything and remove the listener. */
export function resetCellHistory() {
    document.removeEventListener('keydown', onKeydown);
    installed = false;
    undoStack = [];
    redoStack = [];
    cells = new WeakMap();
    saving = 0;
    busy = false;
}

function onKeydown(e) {
    if (e.defaultPrevented || e.isComposing || e.altKey) return;
    if (!(e.ctrlKey || e.metaKey)) return;

    const key = e.key.toLowerCase();
    let direction = null;
    if (key === 'z') direction = e.shiftKey ? 'redo' : 'undo';
    else if (key === 'y' && e.ctrlKey && !e.shiftKey) direction = 'redo';
    if (!direction || !ownsKey(document.activeElement)) return;

    e.preventDefault();
    step(direction).catch((err) => {
        // step() catches its own failures; this is the last line, so a bug in
        // the history can never surface as an unhandled rejection.
        busy = false;
        console.error('cell-history: step failed', err);
    });
}

// Whether this keypress is ours or the browser's.
function ownsKey(el) {
    if (document.body.classList.contains('modal-open')) return false;
    if (!el || el === document.body || el === document.documentElement) return true;

    const cell = cells.get(el);
    if (cell) return !cell.dirty();

    return !isEditable(el);
}

const NON_TEXT_INPUTS = ['checkbox', 'radio', 'button', 'submit', 'reset', 'range', 'color', 'file', 'image'];

function isEditable(el) {
    if (el.matches('textarea, select, [contenteditable=""], [contenteditable="true"]')) return true;

    return el.tagName === 'INPUT' && !NON_TEXT_INPUTS.includes(el.type);
}

async function step(direction) {
    if (busy || saving > 0) return;

    const undoing = direction === 'undo';
    const from = undoing ? undoStack : redoStack;
    const entry = from.pop();
    if (!entry) {
        notify(undoing ? 'Nothing to undo' : 'Nothing to redo', 'secondary');
        return;
    }

    const holding = undoing ? entry.after : entry.before;
    const value = undoing ? entry.before : entry.after;
    const { input } = entry;

    // Dropped, not put back: a cell that has moved on will not come back to
    // this entry's value, so keeping it would only refuse again next time.
    if (!input.isConnected || input.readOnly || input.disabled || !entry.holds(holding)) {
        notify(`Can't ${direction} the change to ${entry.label} — it has changed since.`, 'warning');
        return;
    }

    // Refused, and kept: the reason belongs to the page and may pass.
    const refusal = entry.refuse?.(input, value);
    if (refusal) {
        from.push(entry);
        notify(refusal, 'warning');
        return;
    }

    busy = true;
    let ok = false;
    try {
        ok = await entry.apply(value);
    } catch (err) {
        console.error('cell-history: apply failed', err);
    } finally {
        busy = false;
    }

    // A failed save leaves the cell red and the toast saying so — today's
    // failed-edit behavior — and the entry where it was, so pressing again retries.
    (ok ? (undoing ? redoStack : undoStack) : from).push(entry);
    if (ok) reveal(input);
}

// Bring the changed cell into view and flash it, so an undo on a forty-row
// grid says *where* it happened. Purely cosmetic, so it may not throw.
function reveal(input) {
    try {
        const rect = input.getBoundingClientRect();
        const offscreen = rect.bottom < 0 || rect.top > window.innerHeight
            || rect.right < 0 || rect.left > window.innerWidth;
        if (offscreen) input.scrollIntoView({ block: 'center', inline: 'nearest' });

        input.classList.remove('cell-flash');
        void input.offsetWidth; // restart the animation on a repeat flash
        input.classList.add('cell-flash');
        input.addEventListener('animationend', () => input.classList.remove('cell-flash'), { once: true });
    } catch (err) {
        console.error('cell-history: reveal failed', err);
    }
}

function notify(message, variant) {
    try {
        showToast(message, { variant });
    } catch (err) {
        console.error('cell-history: toast failed', err);
    }
}
