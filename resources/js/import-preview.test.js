import { beforeEach, describe, expect, it } from 'vitest';
import {
    applyRuleResult, fanOutToLabel, insertCategoryOption, openingCoverageLine, openingRowCounts, ruleStatusLine,
} from './import-preview';

// The server decides which rows a rule write moved and what each now resolves
// to; this only paints that answer. jsdom needs no stubs here — nothing in the
// helper reads layout.
function mountRows(rows) {
    document.body.innerHTML = rows.map(({ index, payee = 'SHELL OIL', rule = null }) => `
        <tr>
            <td>
                <select name="rows[${index}][category_id]">
                    <option value="">— Uncategorized —</option>
                    <option value="7">Gas</option>
                    <option value="9">Dining</option>
                </select>
                <button class="rule-btn${rule ? ' is-editing' : ''}"
                        data-row="${index}"
                        data-payee="${payee}"
                        data-add-pattern="${payee}"
                        data-pattern="${rule ? rule.pattern : payee}"
                        ${rule ? `data-rule-id="${rule.id}" data-match="${rule.match_field}" data-category="${rule.category_id}"` : ''}>
                    <span class="rule-icon-add"></span>
                    <span class="rule-icon-edit"></span>
                </button>
            </td>
        </tr>
    `).join('');

    return document.body;
}

const select = (i) => document.querySelector(`select[name="rows[${i}][category_id]"]`);
const button = (i) => document.querySelector(`.rule-btn[data-row="${i}"]`);

const GAS_RULE = { id: 12, pattern: 'SHELL OIL', match_field: 'payee', category_id: 7 };

describe('applyRuleResult', () => {
    beforeEach(() => {
        document.body.innerHTML = '';
    });

    it('sets the category on exactly the rows the server named', () => {
        const root = mountRows([{ index: 0 }, { index: 1 }, { index: 2 }]);

        applyRuleResult(root, [
            { row: 0, value: 7, rule: GAS_RULE },
            { row: 2, value: 7, rule: GAS_RULE },
        ]);

        expect(select(0).value).toBe('7');
        expect(select(1).value).toBe('');
        expect(select(2).value).toBe('7');
    });

    // A row a rule now holds offers Edit — the rule that decided it is
    // otherwise unidentifiable, since a rule match is deliberately unbadged.
    it('puts a claimed row into edit mode, prefilled from the rule', () => {
        const root = mountRows([{ index: 0 }]);

        applyRuleResult(root, [{ row: 0, value: 7, rule: GAS_RULE }]);

        const btn = button(0);
        expect(btn.classList.contains('is-editing')).toBe(true);
        expect(btn.dataset.ruleId).toBe('12');
        expect(btn.dataset.pattern).toBe('SHELL OIL');
        expect(btn.dataset.match).toBe('payee');
        expect(btn.dataset.category).toBe('7');
    });

    // The half that only an edit can produce: a narrowed pattern lets a row go,
    // and it has to come back offering Add with its own derived pattern — not
    // the rule's, which is what the button was carrying a moment ago.
    it('returns a released row to add mode with its own derived pattern', () => {
        const root = mountRows([{ index: 0, payee: 'SHELL OIL 1180', rule: GAS_RULE }]);

        applyRuleResult(root, [{ row: 0, value: null, rule: null }]);

        const btn = button(0);
        expect(btn.classList.contains('is-editing')).toBe(false);
        expect(btn.dataset.ruleId).toBeUndefined();
        expect(btn.dataset.match).toBeUndefined();
        expect(btn.dataset.category).toBeUndefined();
        expect(btn.dataset.pattern).toBe('SHELL OIL 1180');
        expect(select(0).value).toBe('');
    });

    // A released row does not necessarily fall to nothing: a rule the edited
    // one was shadowing may take it, and the button must then point at *that*
    // rule rather than staying on the one just edited.
    it('repoints a released row at whichever rule picked it up', () => {
        const root = mountRows([{ index: 0, rule: GAS_RULE }]);
        const other = { id: 30, pattern: 'OIL', match_field: 'payee', category_id: 9 };

        applyRuleResult(root, [{ row: 0, value: 9, rule: other }]);

        const btn = button(0);
        expect(btn.classList.contains('is-editing')).toBe(true);
        expect(btn.dataset.ruleId).toBe('30');
        expect(btn.dataset.category).toBe('9');
        expect(select(0).value).toBe('9');
    });

    it('reports how many rows it actually painted', () => {
        const root = mountRows([{ index: 0 }, { index: 1 }]);

        expect(applyRuleResult(root, [
            { row: 0, value: 9, rule: GAS_RULE },
            { row: 1, value: 9, rule: GAS_RULE },
        ])).toBe(2);
    });

    // An errored row renders no category cell, so it has nothing to paint even
    // though a memo rule can still match one.
    it('skips a row that is not on the page', () => {
        const root = mountRows([{ index: 0 }]);

        expect(applyRuleResult(root, [
            { row: 0, value: 7, rule: GAS_RULE },
            { row: 41, value: 7, rule: GAS_RULE },
        ])).toBe(1);
    });

    it('changes nothing when the write moved no rows', () => {
        const root = mountRows([{ index: 0 }]);

        expect(applyRuleResult(root, [])).toBe(0);
        expect(select(0).value).toBe('');
        expect(button(0).classList.contains('is-editing')).toBe(false);
    });
});

describe('ruleStatusLine', () => {
    it('counts the rows a new rule took', () => {
        expect(ruleStatusLine({ editing: false, using: 3 }))
            .toBe('Rule added — 3 rows on this page now use it.');
    });

    it('speaks of one row in the singular', () => {
        expect(ruleStatusLine({ editing: false, using: 1 }))
            .toBe('Rule added — 1 row on this page now uses it.');
    });

    // Said out loud rather than left as a message that looks like nothing
    // happened: a pattern that matches none of the file is the likeliest
    // mistake, and the rule was still written.
    it('says so when a rule matches nothing', () => {
        expect(ruleStatusLine({ editing: false, using: 0 }))
            .toBe('Rule added — no rows on this page match it.');
        expect(ruleStatusLine({ editing: true, using: 0, released: 2 }))
            .toBe('Rule updated — no rows on this page match it any more.');
    });

    it('names the rows an edit let go', () => {
        expect(ruleStatusLine({ editing: true, using: 1, released: 2 }))
            .toBe('Rule updated — 1 row on this page now uses it, and 2 rows no longer do.');
    });

    it('leaves the clause off when an edit released nothing', () => {
        expect(ruleStatusLine({ editing: true, using: 4, released: 0 }))
            .toBe('Rule updated — 4 rows on this page now use it.');
    });
});

describe('the starting-balance note', () => {
    const box = (i, attrs) => `<input type="checkbox" name="rows[${i}][import]" value="1" ${attrs}>`;

    it('counts only the checked rows, and which of them the starting balance holds', () => {
        document.body.innerHTML = [
            box(0, 'checked data-in-opening'),
            box(1, 'checked'),
            box(2, 'data-in-opening'),
            // The page's other checkboxes are not rows.
            '<input type="checkbox" name="remember_layout" checked>',
        ].join('');

        expect(openingRowCounts(document.body)).toEqual({ covered: 1, checked: 2 });

        document.querySelector('[name="rows[0][import]"]').checked = false;
        expect(openingRowCounts(document.body)).toEqual({ covered: 0, checked: 1 });
    });

    it('says which checked rows it speaks for', () => {
        expect(openingCoverageLine({ covered: 3, checked: 3 })).toBe('That covers every checked row.');
        expect(openingCoverageLine({ covered: 3, checked: 5 }))
            .toBe('That covers 3 of the 5 checked rows; the rest will change the balance.');
    });
});

describe('fanOutToLabel', () => {
    // The card's own picker carries data-label too and lives outside the table,
    // which is exactly what the tbody scope is for.
    function mountLabelCard(rows) {
        document.body.innerHTML = `
            <div>
                <select id="card" data-label="Groceries" form="commitForm">
                    <option value="">— Uncategorized —</option>
                    <option value="7">Food</option>
                </select>
                <table><tbody>
                    ${rows.map(({ index, label }) => `
                        <tr><td><select name="rows[${index}][category_id]"
                                       ${label ? `data-label="${label}"` : ''}>
                            <option value="">— Uncategorized —</option>
                            <option value="7">Food</option>
                            <option value="9">Rent</option>
                        </select></td></tr>
                    `).join('')}
                </tbody></table>
            </div>`;

        return document.body;
    }

    const row = (i) => document.querySelector(`select[name="rows[${i}][category_id]"]`);

    it('sets every row carrying the label', () => {
        const root = mountLabelCard([{ index: 0, label: 'Groceries' }, { index: 1, label: 'Groceries' }]);

        expect(fanOutToLabel(root, 'Groceries', '7')).toBe(2);
        expect(row(0).value).toBe('7');
        expect(row(1).value).toBe('7');
    });

    it('leaves rows carrying a different label alone', () => {
        const root = mountLabelCard([{ index: 0, label: 'Groceries' }, { index: 1, label: 'Rent' }]);

        fanOutToLabel(root, 'Groceries', '7');

        expect(row(0).value).toBe('7');
        expect(row(1).value).toBe('');
    });

    it('leaves untagged rows alone', () => {
        const root = mountLabelCard([{ index: 0, label: 'Groceries' }, { index: 1, label: null }]);

        fanOutToLabel(root, 'Groceries', '7');

        expect(row(1).value).toBe('');
    });

    it('never touches the card picker that fired it', () => {
        const root = mountLabelCard([{ index: 0, label: 'Groceries' }]);
        document.querySelector('#card').value = '7';

        fanOutToLabel(root, 'Groceries', '9');

        expect(document.querySelector('#card').value).toBe('7');
    });

    it('clears rows when the picker is set back to blank', () => {
        const root = mountLabelCard([{ index: 0, label: 'Groceries' }]);
        row(0).value = '7';

        fanOutToLabel(root, 'Groceries', '');

        expect(row(0).value).toBe('');
    });

    it('does nothing without a label', () => {
        const root = mountLabelCard([{ index: 0, label: 'Groceries' }]);

        expect(fanOutToLabel(root, undefined, '7')).toBe(0);
        expect(row(0).value).toBe('');
    });
});

describe('insertCategoryOption', () => {
    const headings = { 1: 'Cash In', 2: 'Cash Out', 3: 'Transfers' };
    const grouped = { separator: ' · ', headings, sort: 'grouped' };
    const alphabetical = { separator: ' · ', headings, sort: 'alphabetical' };

    function picker(html) {
        document.body.innerHTML = `<select>${html}</select>`;

        return document.querySelector('select');
    }

    const texts = (group) => [...group.querySelectorAll('option')].map((o) => o.text);
    const labels = (select) => [...select.querySelectorAll('optgroup')].map((g) => g.label);

    describe('grouped', () => {
        it('appends to an existing group, last as the server will draw it', () => {
            const select = picker(`
                <optgroup label="Cash Out · Housing"><option value="1">Rent</option><option value="2">Utilities</option></optgroup>`);

            insertCategoryOption(select, { id: '9', name: 'Insurance', heading: 'Cash Out', group: 'Housing' }, grouped);

            expect(texts(select.querySelector('optgroup'))).toEqual(['Rent', 'Utilities', 'Insurance']);
        });

        it('slots a new group by section, then group name', () => {
            const select = picker(`
                <optgroup label="Cash In · Income"><option value="1">Paycheck</option></optgroup>
                <optgroup label="Cash Out · Housing"><option value="2">Rent</option></optgroup>
                <optgroup label="Cash Out · Travel"><option value="3">Flights</option></optgroup>`);

            insertCategoryOption(select, { id: '9', name: 'Groceries', heading: 'Cash Out', group: 'Food' }, grouped);

            expect(labels(select)).toEqual(['Cash In · Income', 'Cash Out · Food', 'Cash Out · Housing', 'Cash Out · Travel']);
        });
    });

    describe('alphabetical', () => {
        const option = (id, name, group) => `<option value="${id}" data-name="${name}" data-group="${group}">${name}</option>`;

        it('inserts by name inside the section rather than appending', () => {
            const select = picker(`<optgroup label="Cash Out">${option(1, 'Fuel', 'Auto')}${option(2, 'Rent', 'Housing')}</optgroup>`);

            const added = insertCategoryOption(select, { id: '9', name: 'Groceries', heading: 'Cash Out', group: 'Food' }, alphabetical);

            expect(texts(select.querySelector('optgroup'))).toEqual(['Fuel', 'Groceries', 'Rent']);
            expect(added.dataset).toMatchObject({ name: 'Groceries', group: 'Food' });
        });

        it('sorts naturally, so 2 comes before 10', () => {
            const select = picker(`<optgroup label="Cash Out">${option(1, 'Item 10', 'Misc')}</optgroup>`);

            insertCategoryOption(select, { id: '9', name: 'Item 2', heading: 'Cash Out', group: 'Misc' }, alphabetical);

            expect(texts(select.querySelector('optgroup'))).toEqual(['Item 2', 'Item 10']);
        });

        it('names the group on both options once a name repeats', () => {
            const select = picker(`<optgroup label="Cash Out">${option(1, 'Insurance', 'Auto')}${option(2, 'Rent', 'Housing')}</optgroup>`);

            insertCategoryOption(select, { id: '9', name: 'Insurance', heading: 'Cash Out', group: 'Home' }, alphabetical);

            expect(texts(select.querySelector('optgroup'))).toEqual(['Insurance (Auto)', 'Insurance (Home)', 'Rent']);
        });

        it('creates a missing section in cash-flow order', () => {
            const select = picker(`<optgroup label="Cash Out">${option(1, 'Rent', 'Housing')}</optgroup>`);

            insertCategoryOption(select, { id: '9', name: 'Paycheck', heading: 'Cash In', group: 'Income' }, alphabetical);

            expect(labels(select)).toEqual(['Cash In', 'Cash Out']);
        });

        it('never re-sorts or relabels the grouped markup a missing sort means', () => {
            const select = picker('<optgroup label="Cash Out · Housing"><option value="1">Rent</option></optgroup>');

            insertCategoryOption(select, { id: '9', name: 'Insurance', heading: 'Cash Out', group: 'Housing' }, { separator: ' · ', headings });

            expect(texts(select.querySelector('optgroup'))).toEqual(['Rent', 'Insurance']);
        });
    });
});
