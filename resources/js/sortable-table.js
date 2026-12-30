/**
 * Click-a-heading sorting for a short list table (`table[data-sortable]`).
 *
 * Purely a view over rows the server already drew: it reorders the `tbody` in
 * the DOM and remembers nothing, so a reload always opens on the server's
 * order. That is deliberate — these lists have a meaningful default (the debts
 * come highest APR first, the accounts in the reader's own order) and a stored
 * sort would quietly replace it.
 *
 * A sortable heading is `<th data-sort-type="text|number">` holding a
 * `.sort-btn`; the cell's sort value is its `data-sort-value`, falling back to
 * its text. The column is found by the heading's position, not by a number
 * written into the markup, so a conditional column cannot shift it. `tfoot`
 * rows are never touched. Cycle: ascending, descending, original order.
 *
 * The way back is also a link: the sort-restore component, a button naming the
 * table's id, shown only while a sort is on. The table carries `.is-sorted` for
 * the same time and fires `tablesort`, which is how a list the reader can drag
 * (reorder-list.js) hides its handles and stands down.
 *
 * Delegated from `document`, so a table drawn after load needs no wiring.
 */
const isBlank = (v) => v === '' || v === '—' || v === '-';

function cellValue(cell) {
    if (!cell) return '';
    const raw = cell.dataset.sortValue ?? cell.textContent;

    return raw.trim();
}

export function sortTable(table, th, direction) {
    const tbody = table.tBodies[0];
    if (!tbody) return;

    const column = th ? [...th.parentElement.children].indexOf(th) : -1;
    const numeric = th?.dataset.sortType === 'number';
    const rows = [...tbody.rows];

    // The server's order, captured once, so the third click can put it back.
    rows.forEach((row, i) => {
        if (row.dataset.sortOrigin === undefined) row.dataset.sortOrigin = String(i);
    });

    const origin = (row) => Number(row.dataset.sortOrigin);
    const sign = direction === 'desc' ? -1 : 1;

    rows.sort((a, b) => {
        if (direction === 'none') return origin(a) - origin(b);

        const x = cellValue(a.cells[column]);
        const y = cellValue(b.cells[column]);

        // Blanks go last whichever way the column runs; a descending sort that
        // led with the empty cells would bury the figures it was asked for.
        if (isBlank(x) || isBlank(y)) {
            if (isBlank(x) && isBlank(y)) return origin(a) - origin(b);

            return isBlank(x) ? 1 : -1;
        }

        const order = numeric
            ? Number(x) - Number(y)
            : x.localeCompare(y, undefined, { numeric: true, sensitivity: 'base' });

        return order === 0 ? origin(a) - origin(b) : order * sign;
    });

    rows.forEach((row) => tbody.appendChild(row));

    table.querySelectorAll('thead th[data-sort-type]').forEach((other) => {
        if (other === th && direction !== 'none') {
            other.setAttribute('aria-sort', direction === 'asc' ? 'ascending' : 'descending');
        } else {
            other.removeAttribute('aria-sort');
        }
    });

    const sorted = direction !== 'none';
    table.classList.toggle('is-sorted', sorted);
    document.querySelectorAll('[data-sort-restore]').forEach((link) => {
        if (link.dataset.sortRestore === table.id) link.hidden = !sorted;
    });
    table.dispatchEvent(new CustomEvent('tablesort'));
}

/**
 * Take the rows as they stand now for the original order. For a list whose rows
 * the reader has just moved: without it, restoring would put back the order
 * from before the move.
 */
export function refreshOrigin(table) {
    table?.querySelectorAll('tbody tr').forEach((row) => delete row.dataset.sortOrigin);
}

export function initSortableTables() {
    document.addEventListener('click', (event) => {
        const target = event.target instanceof Element ? event.target : null;

        const restore = target?.closest('[data-sort-restore]');
        if (restore) {
            const sortedTable = document.getElementById(restore.dataset.sortRestore);
            if (!sortedTable) return;
            // The link is about to hide, so focus goes to the heading it undid.
            const heading = sortedTable.querySelector('th[aria-sort] .sort-btn');
            sortTable(sortedTable, null, 'none');
            heading?.focus();
            return;
        }

        const button = target?.closest('.sort-btn');
        const th = button?.closest('th[data-sort-type]');
        const table = th?.closest('table[data-sortable]');

        if (!table) return;

        const current = th.getAttribute('aria-sort');
        const next = current === null ? 'asc' : current === 'ascending' ? 'desc' : 'none';

        sortTable(table, th, next);
    });
}
