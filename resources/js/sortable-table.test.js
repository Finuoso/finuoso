import { beforeEach, describe, expect, it } from 'vitest';
import { initSortableTables } from './sortable-table';

initSortableTables();

function mount() {
    document.body.innerHTML = `
        <table data-sortable>
            <thead><tr>
                <th data-sort-type="text"><button class="sort-btn" id="name">Name</button></th>
                <th class="d-none" data-sort-type="text"><button class="sort-btn">Hidden</button></th>
                <th data-sort-type="number"><button class="sort-btn" id="amt">Amount</button></th>
                <th></th>
            </tr></thead>
            <tbody>
                <tr><td>Beta</td><td>x</td><td data-sort-value="10.00">$10</td><td></td></tr>
                <tr><td>alpha</td><td>x</td><td data-sort-value="2.50">$2.50</td><td></td></tr>
                <tr><td>Gamma</td><td>x</td><td data-sort-value="">—</td><td></td></tr>
                <tr><td>Delta</td><td>x</td><td data-sort-value="100.00">$100</td><td></td></tr>
            </tbody>
            <tfoot><tr><td>Total</td><td></td><td>$112.50</td><td></td></tr></tfoot>
        </table>`;
}

const names = () => [...document.querySelectorAll('tbody tr')].map((r) => r.cells[0].textContent);
const click = (id) => document.getElementById(id).click();

describe('sortable-table', () => {
    beforeEach(mount);

    it('sorts text ascending, descending, then restores the server order', () => {
        click('name');
        expect(names()).toEqual(['alpha', 'Beta', 'Delta', 'Gamma']);
        click('name');
        expect(names()).toEqual(['Gamma', 'Delta', 'Beta', 'alpha']);
        click('name');
        expect(names()).toEqual(['Beta', 'alpha', 'Gamma', 'Delta']);
    });

    it('sorts numbers by data-sort-value, not text, and keeps blanks last both ways', () => {
        click('amt');
        expect(names()).toEqual(['alpha', 'Beta', 'Delta', 'Gamma']);
        click('amt');
        expect(names()).toEqual(['Delta', 'Beta', 'alpha', 'Gamma']);
    });

    it('finds the column by header position even past a hidden heading', () => {
        click('amt');
        expect(document.querySelector('tbody tr').cells[2].dataset.sortValue).toBe('2.50');
    });

    it('sets aria-sort on the active heading only and never moves the footer', () => {
        click('name');
        click('amt');
        const heads = [...document.querySelectorAll('th')];
        expect(heads[0].hasAttribute('aria-sort')).toBe(false);
        expect(heads[2].getAttribute('aria-sort')).toBe('ascending');
        click('amt');
        expect(heads[2].getAttribute('aria-sort')).toBe('descending');
        expect(document.querySelector('tfoot td').textContent).toBe('Total');
    });
});
