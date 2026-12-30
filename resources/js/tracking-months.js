// The tracking worksheet's month actions: pick months by their column heading,
// then fill them from the ledger or the budget, copy another month onto them,
// or clear them.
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

    // The three month actions, by the modal each opens: its title, what it
    // says while it counts, where it counts, how it describes the count, and
    // the figure that has to be non-zero for the confirm to be worth pressing.
    const actions = {
        '#clearMonthsModal': {
            title: (where) => `Clear ${where}?`,
            checking: 'Checking what this would remove…',
            impact: `/tracking/${year}/clear-impact`,
            describe: describeClear,
            count: (impact) => impact.entries,
        },
        '#fillMonthsModal': {
            title: (where) => `Fill ${where} from your ledger?`,
            checking: 'Checking what this would fill in…',
            impact: `/backfill/${year}/ledger-impact`,
            describe: describeFill,
            // Not `cells`: replacing an estimate is something to write too.
            count: (impact) => impact.changes,
        },
        '#fillBudgetModal': {
            title: (where) => `Fill ${where} from your budget?`,
            checking: 'Checking what this would fill in…',
            impact: `/tracking/${year}/budget-impact`,
            describe: describeBudgetFill,
            count: (impact) => impact.cells,
        },
        // The one action with a choice inside its confirm: which month to copy
        // from. Its select posts with the form; the count is re-taken whenever
        // it changes, so the confirm never quotes a different source.
        '#copyMonthModal': {
            title: (where) => `Copy a month onto ${where}?`,
            checking: 'Checking what this would change…',
            impact: `/tracking/${year}/copy-impact`,
            describe: describeCopy,
            count: (impact) => impact.cells + impact.replaced,
            prepare: (modal, months) => {
                const from = modal.querySelector('[data-copy-from]');
                from.value = String(defaultSource([...from.options].map((o) => Number(o.value)), months));
            },
            query: (modal) => `&from=${modal.querySelector('[data-copy-from]').value}`,
        },
    };

    root.querySelector('#copyMonthModal [data-copy-from]')
        ?.addEventListener('change', () => measure('#copyMonthModal'));

    async function open(selector) {
        const modal = root.querySelector(selector);
        const action = actions[selector];
        if (!modal || !action) return;

        const months = chosen();
        writeFields(modal, months);
        action.prepare?.(modal, months);
        modal.querySelector('.modal-title').textContent = action.title(monthNames(months));
        window.bootstrap?.Modal.getOrCreateInstance(modal).show();

        await measure(selector);
    }

    // Counted on demand behind a disabled button, so the confirm can never
    // quote a guess. A second count started before the first lands wins: the
    // copy's source can change while one is on the wire.
    let latest = 0;
    async function measure(selector) {
        const modal = root.querySelector(selector);
        const action = actions[selector];
        const months = chosen();
        const scope = modal.querySelector('ul');
        const error = modal.querySelector('.alert');
        const confirm = modal.querySelector('[type="submit"]');
        const ticket = ++latest;

        error.classList.add('d-none');
        scope.textContent = action.checking;
        confirm.disabled = true;

        const query = months.map((m) => `months[]=${m}`).join('&') + (action.query?.(modal) ?? '');

        try {
            const impact = await request(`${action.impact}?${query}`);
            if (ticket !== latest) return;
            scope.replaceChildren(...action.describe(impact).map((text) => {
                const li = document.createElement('li');
                li.textContent = text;
                return li;
            }));
            // Nothing to write is not an error, but it is not a button either.
            confirm.disabled = action.count(impact) === 0;
        } catch (err) {
            if (ticket !== latest) return;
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

/**
 * What filling would write — backfill's own describeImpact, scoped to months:
 * the empty cells, the estimates it replaces and its own earlier figures it
 * brings up to date (WorksheetFill::ledgerPlan()), and what it leaves alone.
 */
export function describeFill(impact) {
    const where = monthNames(impact.months ?? []);
    const estimates = impact.estimates ?? 0;
    const refreshed = impact.refreshed ?? 0;
    const cleared = impact.cleared ?? 0;

    if (impact.cells + estimates + refreshed + cleared === 0) {
        return [impact.occupied > 0
            ? `Every ${where} figure your ledger covers is already on the worksheet — there is nothing to add.`
            : `Your ledger has no categorized ${where} transactions to add.`];
    }

    const lines = [];

    if (impact.cells > 0) {
        lines.push(`${plural(impact.cells, 'empty cell', 'empty cells')} will be filled in from your ledger.`);
    }

    if (estimates > 0) {
        lines.push(`${plural(estimates, 'estimated cell', 'estimated cells')} will be replaced with your ledger's figure.`);
    }

    if (refreshed > 0) {
        lines.push(`${plural(refreshed, 'cell', 'cells')} filled from your ledger earlier will be updated to match it now.`);
    }

    if (cleared > 0) {
        lines.push(`${plural(cleared, 'cell', 'cells')} filled from your ledger earlier will be cleared, because your ledger `
            + 'no longer has a total there.');
    }

    if (impact.notes > 0) {
        lines.push(impact.notes === 1
            ? 'A note written on one of those cells goes with it.'
            : `${impact.notes} notes written on those cells go with them.`);
    }

    lines.push(`Across ${plural(impact.categories, 'category', 'categories')}.`);

    if (impact.occupied > 0) {
        lines.push(`${plural(impact.occupied, 'cell keeps its figure', 'cells keep their figures')}`
            + ' — anything you typed or imported is never changed.');
    }

    return lines;
}

/**
 * What filling from the budget would write: Fill from ledger's shape, with the
 * budget as the source and the estimate marking said out loud.
 */
export function describeBudgetFill(impact) {
    const where = monthNames(impact.months ?? []);

    if (impact.cells === 0) {
        return [impact.occupied > 0
            ? `Every ${where} line with a budget already has a figure on the worksheet — there is nothing to add.`
            : `Nothing is budgeted for ${impact.year}, so there is nothing to fill ${where} with.`];
    }

    const lines = [
        `${plural(impact.cells, 'empty cell', 'empty cells')} across `
            + `${plural(impact.categories, 'category', 'categories')} will be filled in with `
            + `${impact.cells === 1 ? "its month's" : "each month's"} share of the budget, marked as `
            + `${impact.cells === 1 ? 'an estimate' : 'estimates'}.`,
    ];

    if (impact.occupied > 0) {
        lines.push(`${plural(impact.occupied, 'cell', 'cells')} already `
            + `${impact.occupied === 1 ? 'holds a figure' : 'hold figures'} and will not be `
            + 'changed — the worksheet stays the source of truth.');
    }

    return lines;
}

/**
 * The month a copy starts from: the latest filled month before the first one
 * being copied onto, since a partly tracked year is usually filled forward;
 * failing that, the latest filled month not being copied onto.
 */
export function defaultSource(filled, targets) {
    const candidates = filled.filter((m) => !targets.includes(m));
    const before = candidates.filter((m) => m < Math.min(...targets));
    const pool = before.length > 0 ? before : candidates;

    return pool.length > 0 ? Math.max(...pool) : filled[filled.length - 1];
}

/**
 * What a copy would do, with what it replaces said apart from what it writes:
 * the one month action that can change a figure already on the worksheet.
 */
export function describeCopy(impact) {
    const from = MONTHS[impact.from - 1];
    const where = monthNames(impact.months ?? []);

    if (impact.source === 0) {
        return [`${from} holds no figures — there is nothing to copy.`];
    }

    if (impact.cells === 0 && impact.replaced === 0) {
        return [`${where} already ${impact.months.length === 1 ? 'matches' : 'match'} ${from} — there is nothing to change.`];
    }

    const lines = [];

    if (impact.cells > 0) {
        lines.push(`${plural(impact.cells, 'empty cell', 'empty cells')} will be filled in from ${from}.`);
    }

    if (impact.replaced > 0) {
        lines.push(`${plural(impact.replaced, 'figure', 'figures')} already on the worksheet will be `
            + `replaced with ${from}'s.`);
    }

    lines.push(`${plural(impact.categories, 'category', 'categories')} in all, marked as estimates.`);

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
