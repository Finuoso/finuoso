import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { initReorderLists, mirrorOrder } from './reorder-list';
import { initSortableTables } from './sortable-table';

initSortableTables();

// Stands in for SortableJS: keeps its options, and lets a test drop a row.
class FakeSortable {
    static last;

    constructor(el, options) {
        this.el = el;
        this.options = { ...options };
        FakeSortable.last = this;
    }

    option(name, value) {
        if (value === undefined) return this.options[name];
        this.options[name] = value;
    }

    drop(row, before) {
        this.el.insertBefore(row, before);
        this.options.onEnd({ oldIndex: 0, newIndex: 1 });
    }
}

function mount() {
    document.body.innerHTML = `
        <ul data-order-mirror="accounts">
            <li data-order-key="1">Beta</li><li data-order-key="2">Alpha</li><li data-order-key="3">Gamma</li>
            <li id="divider"></li>
        </ul>
        <button data-sort-restore="t" hidden>Back to my order</button>
        <table id="t" data-sortable>
            <thead><tr><th></th><th data-sort-type="text"><button class="sort-btn" id="name">Name</button></th></tr></thead>
            <tbody data-reorder-url="/order" data-reorder-mirror="accounts">
                <tr data-reorder-id="1"><td><span class="drag-handle" tabindex="0"></span></td><td>Beta</td></tr>
                <tr data-reorder-id="2"><td><span class="drag-handle" tabindex="0"></span></td><td>Alpha</td></tr>
                <tr data-reorder-id="3"><td><span class="drag-handle" tabindex="0"></span></td><td>Gamma</td></tr>
                <tr><td></td><td>Closed</td></tr>
            </tbody>
        </table>`;
}

const names = () => [...document.querySelectorAll('tbody tr')].map((r) => r.cells[1].textContent);
const menu = () => [...document.querySelectorAll('[data-order-mirror] li')].map((li) => li.textContent);
const row = (id) => document.querySelector(`[data-reorder-id="${id}"]`);
const restore = () => document.querySelector('[data-sort-restore]');
const sort = () => document.getElementById('name').click();
const settle = () => new Promise((resolve) => setTimeout(resolve));
const press = (id, key) => {
    const event = new KeyboardEvent('keydown', { key, bubbles: true, cancelable: true });
    row(id).querySelector('.drag-handle').dispatchEvent(event);
    return event;
};

describe('reorder-list', () => {
    let save;
    let reload;

    beforeEach(() => {
        mount();
        save = vi.fn().mockResolvedValue({});
        reload = vi.fn();
        initReorderLists({ Sortable: FakeSortable, save, reload });
    });
    afterEach(() => document.getElementById('reorderStatus')?.remove());

    it('saves every movable row in its new order after a drop, and redraws the menu', async () => {
        FakeSortable.last.drop(row(3), row(1));
        await settle();
        expect(save).toHaveBeenCalledExactlyOnceWith('/order', [3, 1, 2]);
        expect(menu()).toEqual(['Gamma', 'Beta', 'Alpha', '']);
    });

    it('does not save a row dropped where it was', async () => {
        FakeSortable.last.options.onEnd({ oldIndex: 1, newIndex: 1 });
        await settle();
        expect(save).not.toHaveBeenCalled();
    });

    it('moves a row with the arrow keys, keeps focus on its handle and says where it went', async () => {
        expect(press(2, 'ArrowUp').defaultPrevented).toBe(true);
        await settle();
        expect(names()).toEqual(['Alpha', 'Beta', 'Gamma', 'Closed']);
        expect(save).toHaveBeenCalledWith('/order', [2, 1, 3]);
        expect(document.activeElement).toBe(row(2).querySelector('.drag-handle'));
        expect(document.getElementById('reorderStatus').textContent).toBe('Moved to 1 of 3');
    });

    it('stops at both ends, so nothing goes below a row with no handle', async () => {
        press(1, 'ArrowUp');
        press(3, 'ArrowDown');
        await settle();
        expect(names()).toEqual(['Beta', 'Alpha', 'Gamma', 'Closed']);
        expect(save).not.toHaveBeenCalled();
    });

    it('sends one save at a time and then only the latest order', async () => {
        let finish;
        save.mockImplementationOnce(() => new Promise((resolve) => { finish = resolve; }));
        press(3, 'ArrowUp');
        press(3, 'ArrowUp');
        press(1, 'ArrowDown');
        expect(save).toHaveBeenCalledTimes(1);
        finish();
        await settle();
        expect(save).toHaveBeenCalledTimes(2);
        expect(save).toHaveBeenLastCalledWith('/order', [3, 2, 1]);
    });

    it('reloads when a save fails', async () => {
        save.mockRejectedValueOnce(new Error('no'));
        press(2, 'ArrowUp');
        await settle();
        expect(reload).toHaveBeenCalledOnce();
    });

    it('stands down while a column is sorted and comes back with the link', async () => {
        sort();
        expect(document.getElementById('t').classList.contains('is-sorted')).toBe(true);
        expect(FakeSortable.last.option('disabled')).toBe(true);
        expect(restore().hidden).toBe(false);
        press(2, 'ArrowDown');
        await settle();
        expect(save).not.toHaveBeenCalled();

        restore().click();
        expect(names()).toEqual(['Beta', 'Alpha', 'Gamma', 'Closed']);
        expect(FakeSortable.last.option('disabled')).toBe(false);
        expect(restore().hidden).toBe(true);
        expect(document.activeElement.id).toBe('name');
    });

    it('restores the order the reader last dragged, not the one the page opened with', async () => {
        sort();
        restore().click();
        FakeSortable.last.drop(row(3), row(1));
        await settle();
        sort();
        restore().click();
        expect(names()).toEqual(['Gamma', 'Beta', 'Alpha', 'Closed']);
    });

    it('moves nothing on a demo page', async () => {
        mount();
        initReorderLists({ Sortable: FakeSortable, save, reload, locked: true });
        press(2, 'ArrowUp');
        await settle();
        expect(names()).toEqual(['Beta', 'Alpha', 'Gamma', 'Closed']);
        expect(save).not.toHaveBeenCalled();
    });

    it('leaves menu entries the list does not hold after the ones it does', () => {
        mirrorOrder(['3', '1'], 'accounts');
        expect(menu()).toEqual(['Gamma', 'Beta', 'Alpha', '']);
        expect(() => mirrorOrder([1], 'missing')).not.toThrow();
    });
});
