// The guided worksheet's staging step.
//
// "Use this figure" used to be a save. It posted, the server redirected, and
// the redirect reset the contribution slider — so a reader who had spent a
// minute placing that handle lost it to a modal that never mentioned it. It
// now pushes the figure onto the spend handle and parks the rows on the model
// form, and one "Save these settings" writes the pair.
//
// Nothing about that is reachable from the PHP suite, which renders this
// modal's markup and never runs a line of the module that fills it. What is
// worth pinning is the arithmetic: the figure that goes on the handle is the
// planned column's own sum, which is neither total the footer used to show.

import { describe, test, expect, beforeEach, vi } from 'vitest';

const fetched = vi.fn();

vi.mock('./api', () => ({ apiFetch: (...args) => fetched(...args) }));

const { initRetirementSpend } = await import('./retirement-spend');

const hidden = vi.fn();

beforeEach(() => {
    fetched.mockReset();
    hidden.mockReset();

    // The module reaches for Bootstrap's own modal to close itself, which jsdom
    // has no more idea about than it does about layout.
    vi.stubGlobal('bootstrap', { Modal: { getOrCreateInstance: () => ({ hide: hidden }) } });

    document.body.innerHTML = `
        <form id="modelForm"><div data-model-estimate hidden></div></form>
        <div id="spendModal">
            <form id="spendForm">
                <input type="hidden" name="source" id="spendSource" value="tracked">
                <input type="hidden" name="source_year" id="spendSourceYear" value="2025">
                <p id="spendModalLead"></p>
                <input type="number" id="spendGrowthPct" name="spend_growth_pct" value="2.5">
                <table><tbody id="spendRows"></tbody></table>
                <span id="spendTodayTotal"></span>
                <span id="spendPlannedTotal"></span>
                <span id="spendFutureTotal"></span>
                <button type="submit" id="spendSubmit" disabled>Use this figure</button>
            </form>
        </div>
    `;

    initRetirementSpend();
});

const seed = (rows) => ({
    source: 'tracked',
    source_year: 2025,
    spend_growth_pct: 2.5,
    months_to_retirement: 120,
    other_groups: [],
    rows,
});

/** Open the modal and let the mocked seed fetch settle. */
async function fill(rows) {
    fetched.mockResolvedValue(seed(rows));
    document.getElementById('spendModal').dispatchEvent(new Event('show.bs.modal'));
    await new Promise((resolve) => setTimeout(resolve, 0));
}

const stagedNames = () => [...document.querySelectorAll('[data-model-estimate] input')]
    .map((input) => [input.name, input.value]);

function submit() {
    const spent = [];
    const listener = (event) => spent.push(event.detail.value);
    document.addEventListener('retirement:set-spend', listener);

    document.getElementById('spendForm').dispatchEvent(
        new Event('submit', { cancelable: true, bubbles: true }),
    );

    document.removeEventListener('retirement:set-spend', listener);
    return spent;
}

describe('the planned total', () => {
    test('is the figure that will land on the slider, and is on screen before it does', async () => {
        await fill([
            { group: 'Housing', today: 2000, planned: 1800, reason: null },
            { group: 'Food', today: 600, planned: 500, reason: null },
        ]);

        // Neither neighbor is this figure: Today is what the groups cost now,
        // Then is the plan grown to the retirement year. The cell sat empty
        // while this form saved and reloaded, so the number being stored was on
        // screen nowhere.
        expect(document.getElementById('spendTodayTotal').textContent).toBe('$2,600');
        expect(document.getElementById('spendPlannedTotal').textContent).toBe('$2,300');
        expect(document.getElementById('spendFutureTotal').textContent).not.toBe('$2,300');
    });
});

describe('staging', () => {
    test('pushes the planned sum onto the handle and parks the rows on the model form', async () => {
        await fill([
            { group: 'Housing', today: 2000, planned: 1800, reason: null },
            { group: 'Food', today: 600, planned: 500, reason: null },
        ]);

        expect(submit()).toEqual([2300]);

        expect(stagedNames()).toEqual([
            ['rows[0][group]', 'Housing'],
            ['rows[0][planned]', '1800'],
            ['rows[1][group]', 'Food'],
            ['rows[1][planned]', '500'],
            ['source', 'tracked'],
            ['source_year', '2025'],
            ['spend_growth_pct', '2.5'],
        ]);

        expect(hidden).toHaveBeenCalled();
    });

    test('carries an edited rate and an edited row, not the seeds', async () => {
        await fill([{ group: 'Housing', today: 2000, planned: 1800, reason: null }]);

        document.querySelector('[data-spend-planned]').value = '1250.5';
        document.getElementById('spendGrowthPct').value = '4';

        // Cents don't survive submit either way, but this pins the rounding
        // happening even without the field losing focus first.
        expect(submit()).toEqual([1251]);
        expect(stagedNames()).toContainEqual(['rows[0][planned]', '1251']);
        expect(stagedNames()).toContainEqual(['spend_growth_pct', '4']);
    });

    test('rounds a decimal auto-fill to whole dollars, like the Today column', async () => {
        await fill([{ group: 'Housing', today: 2000, planned: 1799.6, reason: null }]);

        expect(document.querySelector('[data-spend-planned]').value).toBe('1800');
    });

    test('rounds an entered decimal on leaving the field', async () => {
        await fill([{ group: 'Housing', today: 2000, planned: 1800, reason: null }]);

        const input = document.querySelector('[data-spend-planned]');
        input.value = '1250.5';
        input.dispatchEvent(new Event('focusout', { bubbles: true }));

        expect(input.value).toBe('1251');
    });

    test('restages from scratch rather than appending on a second pass', async () => {
        await fill([{ group: 'Housing', today: 2000, planned: 1800, reason: null }]);

        submit();
        submit();

        expect(stagedNames().filter(([name]) => name === 'rows[0][group]')).toHaveLength(1);
    });

    test('a reset makes the next open ask the server again', async () => {
        await fill([{ group: 'Housing', today: 2000, planned: 1800, reason: null }]);
        expect(fetched).toHaveBeenCalledTimes(1);

        // Without this the `loaded` guard would reopen the worksheet on the very
        // answers the reader just threw away.
        document.dispatchEvent(new CustomEvent('retirement:reset'));
        await fill([{ group: 'Housing', today: 2000, planned: 1800, reason: null }]);

        expect(fetched).toHaveBeenCalledTimes(2);
    });
});
