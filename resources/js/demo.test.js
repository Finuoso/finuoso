// Demo mode's lock: nothing that writes can be touched, everything that only
// explores still works, and a page re-enabling its own controls cannot undo it.

import { afterEach, beforeEach, describe, expect, test, vi } from 'vitest';
import Sortable from 'sortablejs';
import { DEMO_WRITE_MESSAGE } from './api';
import { DEMO_LOCK_NOTE, demoSortable, initDemoGuard, initDemoLock, lockKind } from './demo';

const flush = () => new Promise((resolve) => setTimeout(resolve, 0));

const page = `
  <form id="post" method="post">
    <input id="name" type="text"><input id="amount" type="text" inputmode="decimal">
    <input id="token" type="hidden"><textarea id="note"></textarea>
    <select id="cat"><option>a</option></select><input id="flag" type="checkbox">
    <button id="save">Save</button><button id="cancel" type="button">Cancel</button>
  </form>
  <form id="get" method="get"><input id="search" type="search"><select id="year"><option>1</option></select><button id="go">Go</button></form>
  <table><tr><td><input id="cell" class="currency-input" inputmode="decimal"></td></tr></table>
  <input id="slider" type="range"><input id="pref" type="checkbox" data-view-pref="budget.groups">
  <div data-demo-live><select id="picker"><option>x</option></select></div>
  <select id="reportSelect"><option>a</option></select><select id="stackedSection"><option>a</option></select>
  <select id="catChart" class="category-chart-select"><option>a</option></select>
  <select id="healthCurveDriver"><option>a</option></select>
  <div class="modal"><form class="modal-content" method="post">
    <div class="modal-body"><input id="modalField" type="text"></div>
    <div class="modal-footer"><button type="submit">Save</button></div>
  </form></div>
  <div class="modal" id="explain"><div class="modal-content"><div class="modal-footer"></div></div></div>`;

describe('the lock', () => {
    let observer;

    beforeEach(() => {
        document.body.setAttribute('data-demo', '');
        document.body.innerHTML = page;
        observer = initDemoLock();
    });

    afterEach(() => {
        observer?.disconnect();
        document.body.removeAttribute('data-demo');
        document.body.innerHTML = '';
    });

    const $ = (id) => document.getElementById(id);

    test('locks what writes: text readonly, everything else disabled', () => {
        expect($('name').readOnly).toBe(true);
        expect($('note').readOnly).toBe(true);
        expect($('cell').readOnly).toBe(true);
        expect($('name').disabled).toBe(false); // readonly keeps the grid's look
        expect($('cat').disabled).toBe(true);
        expect($('flag').disabled).toBe(true);
        expect($('save').disabled).toBe(true);
    });

    test('leaves alone what only explores', () => {
        for (const id of ['search', 'year', 'go', 'slider', 'pref', 'picker', 'cancel', 'token', 'reportSelect', 'stackedSection', 'catChart', 'healthCurveDriver']) {
            expect([$(id).disabled, $(id).readOnly ?? false], id).toEqual([false, false]);
        }
    });

    test('notes a locked dialog once, and only a locked one', () => {
        const notes = document.querySelectorAll('.demo-lock-note');
        expect(notes).toHaveLength(1);
        expect(notes[0].textContent).toBe(DEMO_LOCK_NOTE);
        expect($('explain').querySelector('.demo-lock-note')).toBeNull();
    });

    test('relocks a control the page re-enables', async () => {
        $('save').disabled = false;
        $('name').readOnly = false;
        await flush();

        expect($('save').disabled).toBe(true);
        expect($('name').readOnly).toBe(true);
    });

    test('locks rows built after load', async () => {
        const row = document.createElement('tr');
        row.innerHTML = '<td><select id="later"><option>a</option></select></td>';
        document.querySelector('table').append(row);
        await flush();

        expect($('later').disabled).toBe(true);
    });
});

test('a real page is never locked', () => {
    document.body.innerHTML = page;
    expect(initDemoLock()).toBeNull();
    expect(document.getElementById('name').readOnly).toBe(false);
    expect(lockKind(document.getElementById('name'))).toBe('readonly'); // the rule, unapplied
    document.body.innerHTML = '';
});

describe('initDemoGuard', () => {
    test('does nothing on a real page', () => {
        expect(initDemoGuard(vi.fn())).toBe(false);
    });

    test('stops a post before any other listener, and lets a GET form through', () => {
        document.body.setAttribute('data-demo', '');
        document.body.innerHTML = '<form id="post" method="post"></form><form id="get" method="get"></form>';
        const notify = vi.fn();
        const later = vi.fn((event) => event.preventDefault());
        initDemoGuard(notify);
        document.addEventListener('submit', later);

        const post = new Event('submit', { bubbles: true, cancelable: true });
        document.getElementById('post').dispatchEvent(post);
        expect(post.defaultPrevented).toBe(true);
        expect(notify).toHaveBeenCalledWith(DEMO_WRITE_MESSAGE);
        expect(later).not.toHaveBeenCalled();

        document.getElementById('get').dispatchEvent(new Event('submit', { bubbles: true, cancelable: true }));
        expect(later).toHaveBeenCalledTimes(1);
        expect(notify).toHaveBeenCalledTimes(1);

        document.removeEventListener('submit', later);
        document.body.removeAttribute('data-demo');
    });
});

test('a demo list cannot be dragged, even when the page asks', () => {
    const list = document.createElement('ul');
    document.body.append(list);
    const DemoSortable = demoSortable(Sortable);

    const sortable = new DemoSortable(list, { disabled: false });
    expect(sortable.option('disabled')).toBe(true);
    sortable.option('disabled', false);
    expect(sortable.option('disabled')).toBe(true);
    list.remove();
});

test('the dashboard grid can be rearranged on a demo page, as on a real one', () => {
    const grid = document.createElement('div');
    grid.id = 'dashboardGrid';
    document.body.append(grid);
    const DemoSortable = demoSortable(Sortable);

    const sortable = new DemoSortable(grid, { disabled: true });
    expect(sortable.option('disabled')).toBe(true);
    sortable.option('disabled', false);
    expect(sortable.option('disabled')).toBe(false);
    sortable.option('disabled', true);
    expect(sortable.option('disabled')).toBe(true);
    grid.remove();
});
