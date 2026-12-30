import { readFileSync } from 'node:fs';
import { expect, test, vi } from 'vitest';
import { Collapse } from 'bootstrap';

// Run the planner's inline handler with real Bootstrap transitions.
const page = readFileSync('resources/views/budget/index.blade.php', 'utf8');
const handler = page.match(/function setEditingVisibility\(editing\) \{[\s\S]*?\n\}/)[0];

test.each([true, false])('reversing a transition ends in the requested edit mode (%s)', editing => {
    vi.useFakeTimers();
    try {
        document.body.innerHTML = '<table><tbody><tr class="category-row collapse"></tr></tbody></table>';
        const table = document.querySelector('table');
        const row = table.querySelector('tr');
        const setVisibility = new Function('categoryTable', 'bootstrap', handler + '\nreturn setEditingVisibility;')(table, { Collapse });
        const change = value => {
            table.classList.toggle('editing', value);
            setVisibility(value);
        };

        row.classList.toggle('show', editing);
        change(!editing);
        expect(row.classList.contains('collapsing')).toBe(true);
        change(editing);
        vi.runAllTimers();
        expect(row.classList.contains('show')).toBe(editing);
        expect(row.classList.contains('collapsing')).toBe(false);
    } finally {
        vi.useRealTimers();
        document.body.replaceChildren();
    }
});
