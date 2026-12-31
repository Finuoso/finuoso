// The JS half of resources/views/tracking/partials/_grid.blade.php.
//
// That file computes the worksheet's aggregate rows — each section's Total and
// Over/Under Budget, the three Summary rows, Cash Remaining, single-month
// mode's "vs Budget" delta cells and the Avg/mo column — as its rows are
// emitted. Every cell below them autosaves, so without this they sat still for
// the whole of a filling-in session and only caught up on a reload.
//
// Avg/mo is the one figure here that is not a statement about the rendered
// grid: it divides the year's tracked entries by the months actually tracked,
// and single-month mode renders one of those months. The other eleven reach it
// as data-off-months on each category row — the same "the server hands facts
// over on attributes" arrangement as the targets below, rather than a second
// mechanism that fetches them.
//
// Every rule here is stated over there too and the two must move together: the
// em dash for "not tracked yet", the U+2212 sign, muted/danger/success, and
// "tracked means a row exists, and an explicit 0 is a row". The two the server
// owns outright — CashFlow::unfavorableWhenOver() and each section's monthly
// target — are read off data attributes rather than restated here.
//
// Deliberately a whole-grid pass rather than a scoped one. A full-year worksheet
// built from the sample category set is 24 x 12 = 288 inputs; one pass reads
// them and writes ~120 cells, which is sub-millisecond and happens at most once
// per 800ms debounce, after a network round trip has already finished. (The
// updateProgress() sweep beside it has always walked the same inputs.) Scoping
// to the edited month and flow would save ~90% of ~1ms and cost a second code
// path that can disagree with the first — Cash Remaining needs all three flows
// for its month regardless. Repainting the whole grid from the DOM instead makes
// this self-healing: an out-of-order save, the ghost-accept button, and anything
// added later all land correctly with no state to maintain.
//
// It is a statement about the *screen*, not the database: a cell cleared but not
// yet saved reads untracked, and a failed save still counts toward the totals.
// Both are what the user is about to commit, a failure already announces itself
// through the autosave indicator and .is-invalid, and updateProgress() has had
// exactly this property all along.

import { formatMoney } from './money-input';

// CashFlow's backing values.
const INCOME = 0;
const EXPENSE = 1;
const TRANSFER = 2;
const FLOWS = [INCOME, EXPENSE, TRANSFER];

// The Blade prints these two; the difference between '−' and a plain hyphen is
// invisible in a diff, so both are named.
const EM_DASH = '—';
const MINUS = '−';

// PHP and JS both sum floats, and a section's monthly target is a sum of
// annual/12 divisions, so a month tracked exactly to budget can land 1e-13 off
// zero — enough to print a red "+$0.00". Every figure is rounded to cents before
// its sign, its tint and its formatting are decided; _grid.blade.php rounds the
// same way, or a reload would flip a tint the user just watched settle. The
// `|| 0` folds -0, which Intl otherwise prints as "-$0.00".
const round2 = (n) => (Math.round(n * 100) / 100) || 0;

/**
 * Repaint every aggregate row from what the grid's inputs currently hold.
 * A no-op on a page with no grid (the empty state renders none).
 */
export function recomputeTrackingTotals(root = document) {
    // Not a bare querySelector: sticky-head.js clones the table — className and
    // all, so the copy is also a .tracking-table — and inserts it *before* the
    // grid, so the first match in the document is the parked header. It holds a
    // thead and nothing else, so every loop below would find no rows and quietly
    // do nothing at all.
    const table = [...root.querySelectorAll('.tracking-table')]
        .find((el) => !el.closest('.grid-head-clone'));
    if (!table) return;

    const { totals, tracked } = readGrid(table);

    paintCreditCells(table);
    paintCategoryDeltas(table);
    paintCategoryAvgs(table);
    paintSectionRows(table, totals, tracked);
    paintOverUnder(table, totals, tracked);
    paintCashRemaining(table, totals, tracked);
    paintFlowAvgs(table, totals, tracked);
    paintCashRemainingAvg(table, totals, tracked);
    paintMonthStatus(root, table, tracked);
}

// Which months the reports count. App\Support\TrackingMonthStatus is the server's
// half: a month counts once it has begun and holds any entry, an explicit 0
// included. Whether it has begun, and the sentence for either answer, arrive as
// attributes. Each carrier (a month heading, or the month's name in single-month
// mode) flips one class; the columns are shaded from the table's data-uncounted,
// which single-month mode does not have.
function paintMonthStatus(root, table, tracked) {
    const uncounted = [];

    for (const el of root.querySelectorAll('[data-month-status]')) {
        // sticky-head.js mirrors the heading's class onto its own copy.
        if (el.closest('.grid-head-clone')) continue;

        const month = Number(el.dataset.month);
        const counted = el.dataset.notStarted === undefined && FLOWS.some((flow) => tracked[flow][month]);
        if (!counted) uncounted.push(month);

        el.classList.toggle('month-uncounted', !counted);
        el.title = (counted ? el.dataset.countedTitle : el.dataset.uncountedTitle) ?? '';
    }

    if (table.dataset.uncounted !== undefined) table.dataset.uncounted = uncounted.join(' ');
}

// The one state here derived from a cell's own value rather than from a data
// attribute, and deliberately so: there is no *policy* to restate.
// unfavorableWhenOver() and each section's monthly target are judgments the
// server owns and hands over on attributes; "this figure is below zero" is
// arithmetic this module already performs four times over.
//
// It lives here rather than in the page's applyVariance() because that is
// row-scoped and driven by the save payload, whose variance[month] is null for a
// category with no budget — which is exactly a cell that can hold a credit and
// still needs the tint. This pass is already whole-grid, already self-healing
// for the ghost-accept tick and out-of-order saves, and already owns round2.
function paintCreditCells(table) {
    for (const input of table.querySelectorAll('.tracking-row .currency-input')) {
        const amount = Number.parseFloat(input.value);
        input.classList.toggle('credit', Number.isFinite(amount) && round2(amount) < 0);
    }
}

// One pass over every category cell, accumulating exactly what the Blade's
// $totals/$tracked accumulators hold — structurally the same loop, which is the
// best defense available against the two drifting apart.
//
// All three flows are initialized whether or not they have categories, mirroring
// the Blade's array_fill_keys over $flows: that is what makes a section with no
// categories at all print $0.00 and an em dash rather than nothing.
function readGrid(table) {
    const totals = {};
    const tracked = {};
    for (const flow of FLOWS) {
        totals[flow] = {};
        tracked[flow] = {};
    }

    for (const row of table.querySelectorAll('tr.tracking-row')) {
        const flow = Number(row.dataset.flow);
        for (const input of row.querySelectorAll('.currency-input')) {
            const month = Number(input.dataset.month);
            const amount = Number.parseFloat(input.value);
            // "Tracked" is "a row exists" and an explicit 0 is a row (the
            // tracking rule). A half-typed "." is neither an amount nor an
            // entry, which is why this is isFinite rather than a blank check.
            const entered = Number.isFinite(amount);
            totals[flow][month] = (totals[flow][month] ?? 0) + (entered ? amount : 0);
            tracked[flow][month] = (tracked[flow][month] ?? false) || entered;
        }

        // The months this render left out, folded in on the same terms. Only
        // Avg/mo reads them: every other painter walks td[data-month], which
        // exists for rendered months alone, so months 1..12 in these maps are
        // harmless to all of them.
        for (const [month, amount] of offMonths(row)) {
            totals[flow][month] = (totals[flow][month] ?? 0) + amount;
            tracked[flow][month] = true;
        }
    }

    return { totals, tracked };
}

/**
 * A category row's stored amounts for the months this render leaves out, as
 * [month, amount] pairs — empty in full-year mode, where the grid holds them
 * all and the Blade emits no attribute. A month absent from the map is a month
 * with no entry, which is precisely the denominator an average divides by.
 */
function offMonths(row) {
    const raw = row.dataset.offMonths;
    if (!raw) return [];

    return Object.entries(JSON.parse(raw))
        .map(([month, amount]) => [Number(month), Number.parseFloat(amount)])
        .filter(([, amount]) => Number.isFinite(amount));
}

/**
 * Each month's budget for a row whose bills make them differ, keyed 1..12, or
 * null where every month is the same and the cells' own target says it.
 */
function budgetMonths(row) {
    return row?.dataset.budgetMonths ? JSON.parse(row.dataset.budgetMonths) : null;
}

/**
 * The year's tracked figure per month *actually tracked* — not a fixed twelfth
 * like Budget/mo, since a category three months into the year has three months
 * of pace to report — and null with nothing tracked at all, which prints an em
 * dash rather than $0.00.
 */
function average(sum, monthCount) {
    return monthCount === 0 ? null : sum / monthCount;
}

// The Over/Under row and every x-tracking-delta cell share one shape: an em dash
// and text-muted when there is nothing to compare against, otherwise a signed
// magnitude tinted by which direction is the bad one for this cash flow.
function paintSigned(cell, diff, noTarget, unfavorableWhenOver) {
    cell.classList.remove('text-muted', 'text-danger', 'text-success');

    if (noTarget) {
        cell.classList.add('text-muted');
        cell.textContent = EM_DASH;
        return;
    }

    const bad = unfavorableWhenOver ? diff > 0 : diff < 0;
    cell.classList.add(bad ? 'text-danger' : 'text-success');
    cell.textContent = (diff >= 0 ? '+' : MINUS) + formatMoney(Math.abs(diff));
}

// One "vs Budget" cell. It carries its own target and its flow's predicate, so
// this needs only the new figure and whether it is tracked at all — see the
// component's own docblock. A target of zero is one: a month none of the
// line's bills fall in.
function paintDelta(cell, actual, isTracked) {
    const raw = cell.dataset.target;
    const target = raw === '' ? null : Number(raw);
    const noTarget = target === null || !isTracked || actual === null;

    paintSigned(cell, noTarget ? 0 : round2(actual - target), noTarget,
        cell.dataset.unfavorableWhenOver === '1');
}

// One Avg/mo cell — the tracking-avg component's JS half. Two ways it is not
// paintSigned(): the figure is unsigned, an average being a level rather than a
// gap, and its no-data state is an untinted em dash rather than a muted one.
// The zero test on the target mirrors the component's `(float) $target === 0.0`.
function paintAvgCell(cell, avg, months) {
    cell.classList.remove('text-danger', 'text-success');

    if (avg === null) {
        cell.textContent = EM_DASH;
        return;
    }

    cell.textContent = formatMoney(round2(avg));

    const raw = cell.dataset.target;
    const budgets = budgetMonths(cell.closest('tr'));
    // An uneven line is judged against the months it tracked, so its target
    // moves as months are filled in.
    const target = budgets && months.length > 0
        ? months.reduce((sum, month) => sum + (budgets[month] ?? 0), 0) / months.length
        : (raw === '' ? null : Number(raw));
    if (target === null || target === 0) return;

    // Rounded before its sign is read, for the reason stated on round2.
    const diff = round2(avg - target);
    const bad = cell.dataset.unfavorableWhenOver === '1' ? diff > 0 : diff < 0;
    cell.classList.add(bad ? 'text-danger' : 'text-success');
}

// A category's own pace: what is on screen plus what this render left out, over
// the count of months either of them tracked.
function paintCategoryAvgs(table) {
    for (const row of table.querySelectorAll('tr.tracking-row')) {
        const cell = row.querySelector('td[data-tracking-avg]');
        if (!cell) continue;

        let sum = 0;
        const months = [];
        for (const input of row.querySelectorAll('.currency-input')) {
            const amount = Number.parseFloat(input.value);
            if (!Number.isFinite(amount)) continue;
            sum += amount;
            months.push(Number(input.dataset.month));
        }
        for (const [month, amount] of offMonths(row)) {
            sum += amount;
            months.push(month);
        }

        paintAvgCell(cell, average(sum, months.length), months);
    }
}

// The section Total and Summary rows' Avg/mo. The denominator is the months in
// which *any* category in the section has an entry — the flow's own tracked
// map, not a per-category count summed up — which is what the server's
// groupBy-then-unique-months does.
function paintFlowAvgs(table, totals, tracked) {
    for (const row of table.querySelectorAll('tr.section-total, tr.summary-row')) {
        const cell = row.querySelector('td[data-tracking-avg]');
        if (!cell) continue;

        const flow = Number(row.dataset.flow);
        paintAvgCell(cell, flowAverage(totals, tracked, flow), trackedMonths(tracked, flow));
    }
}

function trackedMonths(tracked, flow) {
    return Object.keys(tracked[flow] ?? {}).filter((month) => tracked[flow][month]);
}

function flowAverage(totals, tracked, flow) {
    const months = trackedMonths(tracked, flow);
    const sum = months.reduce((carry, month) => carry + (totals[flow][month] ?? 0), 0);

    return average(sum, months.length);
}

// Cash Remaining's Avg/mo: the same in − out − transfers at the average pace
// instead of in one month, and the one avg cell with no target — so it is
// tinted by its own sign, exactly as the month columns beside it are. Null when
// no flow has an average at all, since "0 average income minus 0 average
// expense" is not a real answer.
function paintCashRemainingAvg(table, totals, tracked) {
    for (const cell of table.querySelectorAll('td[data-cash-remaining-avg]')) {
        const averages = FLOWS.map((flow) => flowAverage(totals, tracked, flow));

        cell.classList.remove('text-danger', 'text-success');
        if (averages.every((avg) => avg === null)) {
            cell.textContent = EM_DASH;
            continue;
        }

        const [income, expense, transfer] = averages.map((avg) => avg ?? 0);
        const remaining = round2(income - expense - transfer);
        cell.classList.add(remaining < 0 ? 'text-danger' : 'text-success');
        cell.textContent = formatMoney(remaining);
    }
}

// Single-month mode only; in full-year mode there are no delta cells to find.
function paintCategoryDeltas(table) {
    for (const row of table.querySelectorAll('tr.tracking-row')) {
        const cell = row.querySelector('td[data-tracking-delta]');
        if (!cell) continue;

        const input = row.querySelector('.currency-input');
        const amount = Number.parseFloat(input?.value ?? '');
        const entered = Number.isFinite(amount);
        paintDelta(cell, entered ? amount : null, entered);
    }
}

// The section Total rows and the Summary rows in one loop, because the Blade
// emits them identically — the Summary restates the very figures the footers
// printed rather than recomputing them, and this keeps that property.
function paintSectionRows(table, totals, tracked) {
    for (const row of table.querySelectorAll('tr.section-total, tr.summary-row')) {
        const flow = Number(row.dataset.flow);
        let onlyMonth = null;

        for (const cell of row.querySelectorAll('td[data-month]')) {
            const month = Number(cell.dataset.month);
            onlyMonth = month;
            cell.textContent = formatMoney(round2(totals[flow][month] ?? 0));
        }

        // A delta cell exists only in single-month mode, where the loop above
        // ran exactly once — so onlyMonth is the month on screen.
        const delta = row.querySelector('td[data-tracking-delta]');
        if (delta && onlyMonth !== null) {
            paintDelta(delta, round2(totals[flow][onlyMonth] ?? 0), tracked[flow][onlyMonth] ?? false);
        }
    }
}

function paintOverUnder(table, totals, tracked) {
    for (const row of table.querySelectorAll('tr.over-under')) {
        const flow = Number(row.dataset.flow);
        const rate = Number(row.dataset.monthlyBudget);
        const budgets = budgetMonths(row);
        const unfavorableWhenOver = row.dataset.unfavorableWhenOver === '1';

        for (const cell of row.querySelectorAll('td[data-month]')) {
            const month = Number(cell.dataset.month);
            // A month nobody in the section has tracked is "not tracked", not
            // "zero spent", so an un-filled-in rest of the year stays neutral.
            const noTarget = rate === 0 || !tracked[flow][month];
            const budget = budgets?.[month] ?? rate;
            paintSigned(cell, round2((totals[flow][month] ?? 0) - budget), noTarget, unfavorableWhenOver);
        }
    }
}

// The one row with its own shape: in − out − transfers, unsigned (formatMoney
// already prints a negative as "-$800.00"), and an em dash when nothing anywhere
// in the month has been tracked.
function paintCashRemaining(table, totals, tracked) {
    for (const row of table.querySelectorAll('tr.cash-remaining')) {
        for (const cell of row.querySelectorAll('td[data-month]')) {
            const month = Number(cell.dataset.month);
            const anyTracked = FLOWS.some((flow) => tracked[flow][month]);
            const remaining = round2(
                (totals[INCOME][month] ?? 0) - (totals[EXPENSE][month] ?? 0) - (totals[TRANSFER][month] ?? 0),
            );

            cell.classList.remove('text-muted', 'text-danger', 'text-success');
            if (!anyTracked) {
                cell.classList.add('text-muted');
                cell.textContent = EM_DASH;
                continue;
            }

            cell.classList.add(remaining < 0 ? 'text-danger' : 'text-success');
            cell.textContent = formatMoney(remaining);
        }
    }
}
