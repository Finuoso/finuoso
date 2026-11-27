import { afterEach, expect, test } from 'vitest';
import { initHealthCompare } from './health-compare';

afterEach(() => {
    document.body.innerHTML = '';
});

function table() {
    document.body.innerHTML = `<table data-level-hover><tr>
        <td id="a-low" data-level="low"></td><td id="a-high" data-level="high"></td>
        <td id="b-low" data-level="low"></td><td id="b-high" data-level="high"></td>
        <td id="label">Net</td></tr></table>`;
    initHealthCompare(document);
}

const lit = () => [...document.querySelectorAll('.level-hover')].map((c) => c.id);

test('hovering a cell lights that level under every plan and nothing else', () => {
    table();
    document.getElementById('a-low').dispatchEvent(new MouseEvent('mouseover', { bubbles: true }));
    expect(lit()).toEqual(['a-low', 'b-low']);

    document.getElementById('b-high').dispatchEvent(new MouseEvent('mouseover', { bubbles: true }));
    expect(lit()).toEqual(['a-high', 'b-high']);
});

test('a cell without a level, or leaving the table, clears the highlight', () => {
    table();
    document.getElementById('a-low').dispatchEvent(new MouseEvent('mouseover', { bubbles: true }));
    document.getElementById('label').dispatchEvent(new MouseEvent('mouseover', { bubbles: true }));
    expect(lit()).toEqual([]);

    document.getElementById('a-low').dispatchEvent(new MouseEvent('mouseover', { bubbles: true }));
    document.querySelector('table').dispatchEvent(new MouseEvent('mouseleave'));
    expect(lit()).toEqual([]);
});

// jsdom has no layout, so the scroller is told its width: too narrow for the
// full table, wide enough once the table is down to one tier.
function pickerTable() {
    document.body.innerHTML = `<div class="card-body">
        <div data-tier-picker hidden><select><option value="low">Low</option><option value="medium" selected>Medium</option></select></div>
        <div class="table-responsive"><table data-level-hover><thead><tr><th colspan="4">Plan</th></tr></thead>
        <tbody><tr><td data-level="low"></td><td data-level="medium"></td></tr></tbody></table></div></div>`;
    const scroller = document.querySelector('.table-responsive');
    const t = document.querySelector('table');
    Object.defineProperty(scroller, 'clientWidth', { value: 300 });
    Object.defineProperty(scroller, 'scrollWidth', { get: () => (t.dataset.tier ? 300 : 600) });
    initHealthCompare(document);

    return { t, picker: document.querySelector('[data-tier-picker]'), select: document.querySelector('select') };
}

test('a table that overflows shows one tier and the picker, and follows the picker', () => {
    const { t, picker, select } = pickerTable();
    expect(t.dataset.tier).toBe('medium');
    expect(picker.hidden).toBe(false);
    expect(t.querySelector('th').getAttribute('colspan')).toBe('1');

    select.value = 'low';
    select.dispatchEvent(new Event('change'));
    expect(t.dataset.tier).toBe('low');
});

test('a table that fits keeps every tier and hides the picker', () => {
    document.body.innerHTML = `<div class="card-body"><div data-tier-picker><select><option value="low">Low</option></select></div>
        <div class="table-responsive"><table data-level-hover><thead><tr><th colspan="4">Plan</th></tr></thead></table></div></div>`;
    initHealthCompare(document);

    expect(document.querySelector('table').dataset.tier).toBeUndefined();
    expect(document.querySelector('[data-tier-picker]').hidden).toBe(true);
    expect(document.querySelector('th').getAttribute('colspan')).toBe('4');
});
