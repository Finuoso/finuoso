// Which months the worksheet says the reports count, repainted after a save.
// TrackingTest pins the markup the server draws; this is the only cover for what
// the browser does to it. The totals themselves are still pinned from the PHP side.

import { afterEach, beforeEach, expect, test } from 'vitest';
import { recomputeTrackingTotals } from './tracking-totals';

const status = (month, extra = '') => `data-month-status data-month="${month}"
    data-uncounted-title="left out" data-counted-title="${month === 8 ? 'in progress' : ''}" ${extra}`;

const cell = (month, value) => `<td data-month="${month}"><input class="currency-input" data-month="${month}" value="${value}"></td>`;

const heading = (month) => document.querySelector(`.real th[data-month="${month}"]`);
const input = (month) => document.querySelector(`input[data-month="${month}"]`);
const table = () => document.querySelector('.real');

beforeEach(() => {
    // The sticky copy comes first in the document, as sticky-head.js inserts it.
    document.body.innerHTML = `
        <div class="grid-head-clone"><table class="tracking-table"><thead><tr>
            <th ${status(7)}></th>
        </tr></thead></table></div>
        <table class="tracking-table real" data-uncounted="7 8 9"><thead><tr>
            <th ${status(6)}></th>
            <th class="month-uncounted month-selected" title="left out" ${status(7)}></th>
            <th class="month-uncounted" title="left out" ${status(8)}></th>
            <th class="month-uncounted" title="left out" ${status(9, 'data-not-started')}></th>
        </tr></thead><tbody>
            <tr class="tracking-row" data-flow="1">${cell(6, '20.00')}${cell(7, '')}${cell(8, '')}${cell(9, '')}</tr>
        </tbody></table>`;
});

afterEach(() => {
    document.body.innerHTML = '';
});

test('the first entry counts a month, an explicit 0 included, and leaves its selection alone', () => {
    input(7).value = '0.00';
    recomputeTrackingTotals();

    expect(table().dataset.uncounted).toBe('8 9');
    expect(heading(7).className).toBe('month-selected');
    expect(heading(7).title).toBe('');
});

test('clearing the last entry leaves the month out again', () => {
    input(6).value = '';
    recomputeTrackingTotals();

    expect(table().dataset.uncounted).toBe('6 7 8 9');
    expect(heading(6).classList.contains('month-uncounted')).toBe(true);
    expect(heading(6).title).toBe('left out');
});

test('the current month takes its in-progress title once it holds an entry', () => {
    input(8).value = '5';
    recomputeTrackingTotals();

    expect(heading(8).classList.contains('month-uncounted')).toBe(false);
    expect(heading(8).title).toBe('in progress');
});

test('a figure typed ahead does not count a month that has not started', () => {
    input(9).value = '99.00';
    recomputeTrackingTotals();

    expect(table().dataset.uncounted).toBe('7 8 9');
    expect(heading(9).title).toBe('left out');
});

test('a ledger suggestion is not an entry', () => {
    input(7).placeholder = '123.45';
    recomputeTrackingTotals();

    expect(table().dataset.uncounted).toBe('7 8 9');
});

test('single-month mode flips the words beside the month and shades no column', () => {
    document.body.innerHTML = `
        <span class="month-nav-status month-uncounted" ${status(7)}></span>
        <table class="tracking-table real"><tbody>
            <tr class="tracking-row" data-flow="0">${cell(7, '10.00')}</tr>
        </tbody></table>`;
    recomputeTrackingTotals();

    expect(document.querySelector('.month-nav-status').className).toBe('month-nav-status');
    expect(table().hasAttribute('data-uncounted')).toBe(false);
});
