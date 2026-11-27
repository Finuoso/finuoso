// The tracking worksheet's month actions: pick months by their column heading,
// then fill them from the ledger or clear them.
//
// A module rather than more of tracking/index.blade.php's inline block, for
// ledger-bulk.js's reason: an inline `<script type="module">` is a thing Vite
// never sees and vitest can therefore never drive, and this has real branches —
// an empty selection, a scoped impact fetch that can fail, and a mode where
// selection does not exist at all.
//
// It reads no layout, so jsdom can drive every line of it: no offsetParent, no
// getBoundingClientRect, no ResizeObserver.
//
// Two things are deliberate. The click listener is bound to the *table element*
// rather than delegated from document, because sticky-head.js parks an
// aria-hidden, pointer-events:none copy of the whole `thead` over the page while
// it is scrolled, and binding to the element is what guarantees a click can
// never land on a copy of a heading rather than the heading. (The copy still
// *shows* the selection: sticky-head.js mirrors each source cell's className on
// every sync.) And the selection lives in a Set here rather than in a
// ViewPreference key — that registry is for how a page draws itself and follows
// a reader between browsers, and a selection made in a session that ended has no
// business surviving it. The same test the ledger's bulk mode fails.

import { releaseModalScrollLock } from './modal-scroll-lock';

/**
 * @param {Document|HTMLElement} root
 * @param {(url: string, opts?: object) => Promise<any>} request
 */
export function initTrackingMonths(
    root = document,
    request = (...args) => window.apiFetch(...args),
) {
    const bar = root.querySelector('[data-tracking-months]');
    if (!bar) return null;

    const year = Number(bar.dataset.year);
    // Single-month mode: one month, fixed, and no selecting. The strip is
    // already rendered live and the headings carry no data-month-select, so the
    // only thing this branch changes is where the month list comes from.
    const fixed = bar.dataset.fixedMonth ? Number(bar.dataset.fixedMonth) : null;

    // The real table, never sticky-head.js's copy of its heading row — the same
    // lookup tracking-totals.js makes, for the same reason.
    const table = [...root.querySelectorAll('.tracking-table')]
        .find((el) => !el.closest('.grid-head-clone'));

    const countEl = bar.querySelector('[data-months-count]');
    const allBtn = bar.querySelector('[data-months-all]');
    const noneBtn = bar.querySelector('[data-months-none]');
    const openers = [...bar.querySelectorAll('[data-months-open]')];

    /** Ticked months, 1-12. Empty and unused in single-month mode. */
    const selected = new Set();

    const selectable = () => (table?.hasAttribute('data-month-select') ? table : null);
    const headings = () => [...(selectable()?.querySelectorAll('th[data-month]') ?? [])];
    const chosen = () => (fixed !== null ? [fixed] : [...selected].sort((a, b) => a - b));

    function toggle(month, on) {
        if (on) selected.add(month); else selected.delete(month);
        render();
    }

    // A whole-grid sweep per click. It is 288 cells at most and it is
    // self-healing — the same trade tracking-totals.js takes for the same
    // reason: one pass with no state to maintain beats a scoped path that can
    // disagree with the first one.
    function paintColumns() {
        const grid = selectable();
        if (!grid) return;

        for (const cell of grid.querySelectorAll('th[data-month], td[data-month]')) {
            const on = selected.has(Number(cell.dataset.month));
            cell.classList.toggle('month-selected', on);
            if (cell.tagName === 'TH') cell.setAttribute('aria-pressed', on ? 'true' : 'false');
        }
    }

    function render() {
        if (fixed !== null) return;

        const count = selected.size;
        paintColumns();

        bar.hidden = count === 0;
        countEl.textContent = count === 0
            ? 'Nothing selected'
            : `${count} month${count === 1 ? '' : 's'} selected: ${monthNames(chosen())}`;

        allBtn?.classList.toggle('d-none', count === headings().length);
        noneBtn?.classList.toggle('d-none', count === 0);
        for (const button of openers) button.disabled = count === 0;
    }

    selectable()?.addEventListener('click', (event) => {
        const heading = event.target.closest('th[data-month]');
        if (heading) toggle(Number(heading.dataset.month), !selected.has(Number(heading.dataset.month)));
    });

    // A heading is role="button", so it has to answer the keys a button does.
    selectable()?.addEventListener('keydown', (event) => {
        if (event.key !== 'Enter' && event.key !== ' ') return;
        const heading = event.target.closest('th[data-month]');
        if (!heading) return;
        event.preventDefault();
        toggle(Number(heading.dataset.month), !selected.has(Number(heading.dataset.month)));
    });

    allBtn?.addEventListener('click', () => {
        for (const heading of headings()) selected.add(Number(heading.dataset.month));
        render();
    });

    noneBtn?.addEventListener('click', () => {
        selected.clear();
        render();
    });

    for (const button of openers) {
        button.addEventListener('click', () => open(button.dataset.monthsOpen));
    }

    async function open(selector) {
        const modal = root.querySelector(selector);
        if (!modal) return;

        const months = chosen();
        const clearing = selector === '#clearMonthsModal';
        const scope = modal.querySelector('ul');
        const error = modal.querySelector('.alert');
        const confirm = modal.querySelector('[type="submit"]');

        writeFields(modal, months);
        modal.querySelector('.modal-title').textContent = clearing
            ? `Clear ${monthNames(months)}?`
            : `Fill ${monthNames(months)} from your ledger?`;
        error.classList.add('d-none');
        scope.textContent = clearing
            ? 'Checking what this would remove…'
            : 'Checking what this would fill in…';
        confirm.disabled = true;
        window.bootstrap?.Modal.getOrCreateInstance(modal).show();

        const query = months.map((m) => `months[]=${m}`).join('&');
        const url = clearing
            ? `/tracking/${year}/clear-impact?${query}`
            : `/backfill/${year}/ledger-impact?${query}`;

        try {
            const impact = await request(url);
            const lines = clearing ? describeClear(impact) : describeFill(impact);
            scope.replaceChildren(...lines.map((text) => {
                const li = document.createElement('li');
                li.textContent = text;
                return li;
            }));
            // Nothing to write is not an error, but it is not a button either.
            confirm.disabled = (clearing ? impact.entries : impact.cells) === 0;
        } catch (err) {
            scope.textContent = '';
            error.textContent = err?.message || 'Could not check what this would do.';
            error.classList.remove('d-none');
        }
    }

    // A locked page reports scrollY as 0 and that zero is what the browser files
    // away to restore, so the release has to happen before the form navigates —
    // the modal scroll-lock rule, and what backfill's own adopt form does.
    for (const form of root.querySelectorAll('[data-months-fields]')) {
        form.closest('form')?.addEventListener('submit', () => releaseModalScrollLock());
    }

    render();

    return { toggle, selected, open };
}

/** The months as a sentence, matching App\Support\MonthParam::list(). */
export function monthNames(months) {
    const names = months.map((m) => MONTHS[m - 1]);
    if (names.length <= 1) return names[0] ?? '';

    return `${names.slice(0, -1).join(', ')} and ${names[names.length - 1]}`;
}

const MONTHS = ['January', 'February', 'March', 'April', 'May', 'June',
    'July', 'August', 'September', 'October', 'November', 'December'];

const plural = (n, one, many) => `${n} ${n === 1 ? one : many}`;

/**
 * What clearing would remove. The ledger line is what stops this reading as a
 * dead end — a stored cell suppresses its ghost, so removing the row is the only
 * way back to "show me what my ledger says", and saying how many come back names
 * the second half of the round trip. It is withheld entirely when accounts are
 * off (a null, not a zero), since we did not measure it.
 */
export function describeClear(impact) {
    if (impact.entries === 0) {
        return [`${monthNames(impact.months)} holds no figures — there is nothing to clear.`];
    }

    const lines = [
        `${plural(impact.entries, 'entry', 'entries')} across `
            + `${plural(impact.categories, 'category', 'categories')} will be removed.`,
    ];

    if (impact.notes > 0) {
        lines.push(impact.notes === 1
            ? 'A note written on one of those cells goes with it.'
            : `${impact.notes} notes written on those cells go with them.`);
    }

    if (impact.ledger_cells > 0) {
        lines.push(`${plural(impact.ledger_cells, 'cell', 'cells')} will go back to showing what `
            + 'your ledger says, ready to accept.');
    }

    return lines;
}

/** What filling would write — backfill's own describeImpact, scoped to months. */
export function describeFill(impact) {
    const where = monthNames(impact.months ?? []);

    if (impact.cells === 0) {
        return [impact.occupied > 0
            ? `Every ${where} figure your ledger covers is already on the worksheet — there is nothing to add.`
            : `Your ledger has no categorized ${where} transactions to add.`];
    }

    const lines = [
        `${plural(impact.cells, 'empty cell', 'empty cells')} across `
            + `${plural(impact.categories, 'category', 'categories')} will be filled in from your ledger.`,
    ];

    if (impact.occupied > 0) {
        lines.push(`${plural(impact.occupied, 'cell', 'cells')} already holds a figure and will not be `
            + 'changed — the worksheet stays the source of truth.');
    }

    return lines;
}

/** The selection, as the hidden months[] the confirm form posts. */
function writeFields(modal, months) {
    const holder = modal.querySelector('[data-months-fields]');
    holder.replaceChildren(...months.map((month) => {
        const input = document.createElement('input');
        input.type = 'hidden';
        input.name = 'months[]';
        input.value = String(month);
        return input;
    }));
}
