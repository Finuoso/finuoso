/**
 * Lists the reader puts in their own order, by dragging a row's handle or with
 * the up and down arrow keys on it. See the list order rule in
 * docs/frontend-rules.md.
 *
 * Markup contract, all server-rendered:
 *   data-reorder-url      on the rows' parent (a tbody, a ul): where the order is PUT
 *   data-reorder-id       on each row that can move; a row without one stays put,
 *                         and nothing can be dropped below it
 *   .drag-handle          inside the row (the drag-handle component)
 *   data-reorder-mirror   optional, on the list: the name of another list on the
 *                         page (`data-order-mirror`) whose children carry a
 *                         `data-order-key`, redrawn in the same order. The navbar
 *                         menus use it, so they never disagree with the page
 *
 * The save is `{ids: [...]}`, every movable row in its new order, which is what
 * App\Http\Controllers\Concerns\SavesListOrder reads. A save that fails reloads,
 * which puts the rows back where the server has them.
 *
 * While a column sort is on (sortable-table.js) the rows are not in the reader's
 * order, so nothing here moves one: a drop would save the sorted order over it.
 *
 * On a touch screen a drag waits for a short press, because a swipe that begins
 * on a handle is usually the reader scrolling.
 */
import { refreshOrigin } from './sortable-table';

const ROW = '[data-reorder-id]';

const idOf = (row) => (/^\d+$/.test(row.dataset.reorderId) ? Number(row.dataset.reorderId) : row.dataset.reorderId);
const rowsOf = (list) => [...list.children].filter((row) => row.matches(ROW));
const isSorted = (list) => list.closest('table')?.classList.contains('is-sorted') ?? false;

/** Redraw the list's mirror, if it has one, in the order just saved. */
export function mirrorOrder(ids, name, root = document) {
    const mirror = name ? root.querySelector(`[data-order-mirror="${name}"]`) : null;
    if (!mirror) return;

    const items = [...mirror.children].filter((item) => item.dataset.orderKey !== undefined);
    // What follows the last item (a divider, a Manage link) stays after it.
    const after = items.at(-1)?.nextSibling ?? null;
    const position = new Map(ids.map((id, i) => [String(id), i]));
    const rank = (item) => position.get(item.dataset.orderKey) ?? ids.length;

    items.sort((a, b) => rank(a) - rank(b)).forEach((item) => mirror.insertBefore(item, after));
}

function announce(message) {
    let region = document.getElementById('reorderStatus');
    if (!region) {
        region = document.createElement('div');
        region.id = 'reorderStatus';
        region.className = 'visually-hidden';
        region.setAttribute('role', 'status');
        document.body.append(region);
    }
    region.textContent = message;
}

/**
 * @param {object} deps
 * @param {Function} deps.Sortable  the SortableJS constructor (the demo's own on a demo page)
 * @param {Function} deps.save      (url, ids) => Promise
 * @param {boolean} [deps.locked]   true on a demo page, where nothing may move
 * @param {Function} [deps.reload]
 */
export function initReorderLists({ Sortable, save, locked = false, reload = () => window.location.reload() }, root = document) {
    root.querySelectorAll('[data-reorder-url]').forEach((list) => {
        let saving = false;
        let again = false;

        // One save at a time, and only the latest order after it: a held arrow
        // key would otherwise race its own requests, and the last to arrive
        // would win rather than the last one made.
        const persist = async () => {
            refreshOrigin(list.closest('table'));
            if (saving) {
                again = true;
                return;
            }
            saving = true;
            try {
                do {
                    again = false;
                    const ids = rowsOf(list).map(idOf);
                    await save(list.dataset.reorderUrl, ids);
                    mirrorOrder(ids, list.dataset.reorderMirror, root);
                } while (again);
            } catch {
                reload();
            } finally {
                saving = false;
            }
        };

        const sortable = new Sortable(list, {
            handle: '.drag-handle',
            draggable: ROW,
            ghostClass: 'sortable-ghost',
            delay: 200,
            delayOnTouchOnly: true,
            onEnd: (e) => {
                if (e.oldIndex !== e.newIndex) persist();
            },
        });

        list.closest('table')?.addEventListener('tablesort', () => sortable.option('disabled', isSorted(list)));

        list.addEventListener('keydown', (e) => {
            if (e.key !== 'ArrowUp' && e.key !== 'ArrowDown') return;
            const handle = e.target instanceof Element ? e.target.closest('.drag-handle') : null;
            const row = handle?.closest(ROW);
            if (!row) return;

            // Before the guards: the page must not scroll under a handle that is
            // already at the end of its list.
            e.preventDefault();
            if (locked || isSorted(list)) return;

            const rows = rowsOf(list);
            const at = rows.indexOf(row);
            const to = e.key === 'ArrowUp' ? at - 1 : at + 1;
            if (to < 0 || to >= rows.length) return;

            if (to < at) rows[to].before(row);
            else rows[to].after(row);
            // Moving a focused element drops its focus.
            handle.focus();
            announce(`Moved to ${to + 1} of ${rows.length}`);
            persist();
        });
    });
}
