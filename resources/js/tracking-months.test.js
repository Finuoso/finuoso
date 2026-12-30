// The tracking worksheet's month selection and its three confirms.
//
// The PHP suite renders the Blade this module drives and never runs a line of
// it, so this file is the only cover these branches have. The server enforces
// every rule again — TrackingController::MONTH_RULES, BackfillController's own
// bounds — and what is tested here is the half that decides what the reader is
// offered and what the confirm claims. A modal saying "3 entries will be
// removed" over a form posting four months is a lie this module tells alone.

import { beforeEach, describe, expect, test, vi } from 'vitest';
import {
    defaultSource, describeBudgetFill, describeClear, describeCopy, describeFill, initTrackingMonths, monthNames,
} from './tracking-months';
import { releaseModalScrollLock } from './modal-scroll-lock';

vi.mock('./modal-scroll-lock', () => ({ releaseModalScrollLock: vi.fn() }));

function mount({ monthMode = false, accounts = true } = {}) {
    const months = monthMode ? [3] : [1, 2, 3];

    document.body.innerHTML = `
        <div class="tracking-months-bar" data-tracking-months data-year="2026"
             ${monthMode ? 'data-fixed-month="3"' : 'hidden'}>
            <span data-months-count>${monthMode ? 'March' : 'Nothing selected'}</span>
            ${monthMode ? '' : `
                <button data-months-all>All</button>
                <button data-months-none class="d-none">None</button>`}
            ${accounts ? `<button data-months-open="#fillMonthsModal" ${monthMode ? '' : 'disabled'}>Fill</button>` : ''}
            <button data-months-open="#fillBudgetModal" ${monthMode ? '' : 'disabled'}>Budget</button>
            <button data-months-open="#clearMonthsModal" ${monthMode ? '' : 'disabled'}>Clear</button>
        </div>
        <table class="tracking-table" ${monthMode ? '' : 'data-month-select'}>
            <thead><tr>
                ${months.map((m) => `<th data-month="${m}">M${m}</th>`).join('')}
            </tr></thead>
            <tbody><tr>
                ${months.map((m) => `<td data-month="${m}"><input></td>`).join('')}
            </tr></tbody>
        </table>
        ${['clearMonthsModal', 'fillMonthsModal', 'fillBudgetModal'].map((id) => `
            <div class="modal" id="${id}">
                <form>
                    <h5 class="modal-title"></h5>
                    <ul></ul>
                    <div class="alert d-none"></div>
                    <div data-months-fields></div>
                    <button type="submit" disabled></button>
                </form>
            </div>`).join('')}
    `;

    // jsdom has no Bootstrap; the module only ever asks it to show a dialog.
    const show = vi.fn();
    window.bootstrap = { Modal: { getOrCreateInstance: () => ({ show }) } };

    return { show };
}

const bar = () => document.querySelector('[data-tracking-months]');
const count = () => document.querySelector('[data-months-count]').textContent;
const heading = (m) => document.querySelector(`th[data-month="${m}"]`);
const clearBtn = () => document.querySelector('[data-months-open="#clearMonthsModal"]');
const posted = (kind) => [...document.querySelectorAll(`#${MODALS[kind]} input[name="months[]"]`)]
    .map((input) => input.value);

const MODALS = { clear: 'clearMonthsModal', fill: 'fillMonthsModal', budget: 'fillBudgetModal' };

beforeEach(() => {
    vi.clearAllMocks();
    document.body.innerHTML = '';
});

describe('selection', () => {
    test('the strip stays hidden until a month is picked', () => {
        mount();
        initTrackingMonths();

        expect(bar().hidden).toBe(true);
        expect(clearBtn().disabled).toBe(true);

        heading(2).click();

        expect(bar().hidden).toBe(false);
        expect(clearBtn().disabled).toBe(false);
        expect(count()).toBe('1 month selected: February');
    });

    test('it names every month it has, in calendar order rather than click order', () => {
        mount();
        initTrackingMonths();

        heading(3).click();
        heading(1).click();

        expect(count()).toBe('2 months selected: January and March');
    });

    test('clicking a selected month gives it back', () => {
        mount();
        initTrackingMonths();

        heading(2).click();
        heading(2).click();

        expect(bar().hidden).toBe(true);
        expect(count()).toBe('Nothing selected');
    });

    test('the column is painted, headings and cells alike', () => {
        mount();
        initTrackingMonths();

        heading(2).click();

        expect(heading(2).classList.contains('month-selected')).toBe(true);
        expect(heading(2).getAttribute('aria-pressed')).toBe('true');
        expect(document.querySelector('td[data-month="2"]').classList.contains('month-selected')).toBe(true);
        expect(heading(1).classList.contains('month-selected')).toBe(false);
    });

    test('All takes the lot and None gives it back', () => {
        mount();
        initTrackingMonths();

        document.querySelector('[data-months-all]').click();
        expect(count()).toBe('3 months selected: January, February and March');
        // Nothing left to offer once everything is picked.
        expect(document.querySelector('[data-months-all]').classList.contains('d-none')).toBe(true);

        document.querySelector('[data-months-none]').click();
        expect(bar().hidden).toBe(true);
    });

    test('a heading answers the keys its role promises', () => {
        mount();
        initTrackingMonths();

        heading(2).dispatchEvent(new KeyboardEvent('keydown', { key: 'Enter', bubbles: true }));

        expect(count()).toBe('1 month selected: February');
    });

    /**
     * The strip is hidden by CSS, but the columns are the reader's own record of
     * what they picked — and single-month mode has neither a selection nor a
     * heading to click.
     */
    test('single-month mode selects nothing and shows the strip anyway', () => {
        mount({ monthMode: true });
        initTrackingMonths();

        expect(bar().hidden).toBe(false);
        expect(clearBtn().disabled).toBe(false);

        heading(3).click();

        expect(heading(3).classList.contains('month-selected')).toBe(false);
        expect(count()).toBe('March');
    });
});

describe('opening a confirm', () => {
    test('it posts the months it named, and names the months it posts', async () => {
        const { show } = mount();
        const request = vi.fn().mockResolvedValue({
            year: 2026, months: [1, 3], entries: 7, categories: 4, notes: 2, ledger_cells: 5,
        });
        initTrackingMonths(document, request);

        heading(3).click();
        heading(1).click();
        clearBtn().click();
        await vi.waitFor(() => expect(request).toHaveBeenCalled());

        expect(show).toHaveBeenCalled();
        expect(posted('clear')).toEqual(['1', '3']);
        expect(request).toHaveBeenCalledWith('/tracking/2026/clear-impact?months[]=1&months[]=3');
        expect(document.querySelector('#clearMonthsModal .modal-title').textContent)
            .toBe('Clear January and March?');

        const lines = [...document.querySelectorAll('#clearMonthsModal li')].map((li) => li.textContent);
        expect(lines[0]).toBe('7 entries across 4 categories will be removed.');
        expect(lines[1]).toBe('2 notes written on those cells go with them.');
        expect(document.querySelector('#clearMonthsModal [type="submit"]').disabled).toBe(false);
    });

    test('single-month mode confirms its own month with nothing ticked', async () => {
        mount({ monthMode: true });
        const request = vi.fn().mockResolvedValue({
            year: 2026, months: [3], entries: 1, categories: 1, notes: 0, ledger_cells: null,
        });
        initTrackingMonths(document, request);

        clearBtn().click();
        await vi.waitFor(() => expect(request).toHaveBeenCalled());

        expect(posted('clear')).toEqual(['3']);
    });

    test('Fill asks the ledger endpoint instead', async () => {
        mount();
        const request = vi.fn().mockResolvedValue({
            year: 2026, months: [2], cells: 9, categories: 3, occupied: 0,
        });
        initTrackingMonths(document, request);

        heading(2).click();
        document.querySelector('[data-months-open="#fillMonthsModal"]').click();
        await vi.waitFor(() => expect(request).toHaveBeenCalled());

        expect(request).toHaveBeenCalledWith('/backfill/2026/ledger-impact?months[]=2');
        expect(posted('fill')).toEqual(['2']);
    });

    test('Fill can be confirmed when all it would do is replace estimates', async () => {
        mount();
        const request = vi.fn().mockResolvedValue({
            year: 2026, months: [2], cells: 0, estimates: 2, refreshed: 0, cleared: 0, changes: 2, categories: 2, occupied: 0,
        });
        initTrackingMonths(document, request);

        heading(2).click();
        document.querySelector('[data-months-open="#fillMonthsModal"]').click();

        await vi.waitFor(() => expect(document.querySelector('#fillMonthsModal [type="submit"]').disabled).toBe(false));
    });

    test('Fill from budget asks the budget endpoint, with or without accounts', async () => {
        mount({ accounts: false });
        const request = vi.fn().mockResolvedValue({
            year: 2026, months: [1, 2], cells: 6, categories: 3, occupied: 0,
        });
        initTrackingMonths(document, request);

        heading(1).click();
        heading(2).click();
        document.querySelector('[data-months-open="#fillBudgetModal"]').click();
        await vi.waitFor(() => expect(request).toHaveBeenCalled());

        expect(request).toHaveBeenCalledWith('/tracking/2026/budget-impact?months[]=1&months[]=2');
        expect(posted('budget')).toEqual(['1', '2']);
        expect(document.querySelector('#fillBudgetModal .modal-title').textContent)
            .toBe('Fill January and February from your budget?');
        expect(document.querySelector('#fillBudgetModal li').textContent)
            .toBe("6 empty cells across 3 categories will be filled in with each month's share of the budget, marked as estimates.");
        expect(document.querySelector('#fillBudgetModal [type="submit"]').disabled).toBe(false);
    });

    /** Nothing to write is not an error, but it is not a button either. */
    test('an empty impact leaves the confirm disabled', async () => {
        mount();
        const request = vi.fn().mockResolvedValue({
            year: 2026, months: [2], entries: 0, categories: 0, notes: 0, ledger_cells: 0,
        });
        initTrackingMonths(document, request);

        heading(2).click();
        clearBtn().click();
        await vi.waitFor(() => expect(request).toHaveBeenCalled());

        expect(document.querySelector('#clearMonthsModal [type="submit"]').disabled).toBe(true);
        expect(document.querySelector('#clearMonthsModal li').textContent)
            .toBe('February holds no figures — there is nothing to clear.');
    });

    test('a failed impact prints the server’s own reason and offers no button', async () => {
        mount();
        const request = vi.fn().mockRejectedValue(new Error('Ledger unavailable.'));
        initTrackingMonths(document, request);

        heading(2).click();
        clearBtn().click();
        await vi.waitFor(() => {
            expect(document.querySelector('#clearMonthsModal .alert').classList.contains('d-none')).toBe(false);
        });

        expect(document.querySelector('#clearMonthsModal .alert').textContent).toBe('Ledger unavailable.');
        expect(document.querySelector('#clearMonthsModal [type="submit"]').disabled).toBe(true);
    });

    /**
     * A locked page reports scrollY as 0, and that zero is what the browser
     * files away to restore — so the release has to happen before the form
     * navigates, not after.
     */
    test('submitting releases the modal scroll lock', () => {
        mount();
        initTrackingMonths();

        document.querySelector('#clearMonthsModal form')
            .dispatchEvent(new Event('submit', { bubbles: true, cancelable: true }));

        expect(releaseModalScrollLock).toHaveBeenCalled();
    });
});

describe('copy', () => {
    test('monthNames matches MonthParam::list()', () => {
        expect(monthNames([])).toBe('');
        expect(monthNames([5])).toBe('May');
        expect(monthNames([5, 6])).toBe('May and June');
        expect(monthNames([5, 6, 7])).toBe('May, June and July');
    });

    /**
     * The line that stops Clear reading as a dead end. It is withheld entirely
     * when the count is null — Accounts is off and nothing was measured — rather
     * than printed as a zero.
     */
    test('the ghosts coming back are named, and only when they were counted', () => {
        const base = { months: [3], entries: 4, categories: 2, notes: 0 };

        expect(describeClear({ ...base, ledger_cells: 3 }).at(-1))
            .toBe('3 cells will go back to showing what your ledger says, ready to accept.');
        expect(describeClear({ ...base, ledger_cells: 0 })).toHaveLength(1);
        // The singular reads as a sentence about one cell, not about "those cells".
        expect(describeClear({ ...base, notes: 1, ledger_cells: 0 })[1])
            .toBe('A note written on one of those cells goes with it.');
        expect(describeClear({ ...base, ledger_cells: null })).toHaveLength(1);
    });

    test('Fill from budget names what it will not touch, and an empty budget', () => {
        expect(describeBudgetFill({ year: 2026, months: [3], cells: 1, categories: 1, occupied: 1 }))
            .toEqual([
                "1 empty cell across 1 category will be filled in with its month's share of the budget, marked as an estimate.",
                '1 cell already holds a figure and will not be changed — the worksheet stays the source of truth.',
            ]);
        expect(describeBudgetFill({ year: 2026, months: [3], cells: 2, categories: 1, occupied: 4 }).at(-1))
            .toBe('4 cells already hold figures and will not be changed — the worksheet stays the source of truth.');
        expect(describeBudgetFill({ year: 2026, months: [3], cells: 0, occupied: 2 })[0])
            .toBe('Every March line with a budget already has a figure on the worksheet — there is nothing to add.');
        expect(describeBudgetFill({ year: 2026, months: [3], cells: 0, occupied: 0 })[0])
            .toBe('Nothing is budgeted for 2026, so there is nothing to fill March with.');
    });

    test('Fill names what it will not touch', () => {
        expect(describeFill({ months: [3], cells: 5, categories: 2, occupied: 3 }).at(-1))
            .toBe('3 cells keep their figures — anything you typed or imported is never changed.');
        expect(describeFill({ months: [3], cells: 0, estimates: 2, refreshed: 1, categories: 3, occupied: 0 }))
            .toEqual([
                "2 estimated cells will be replaced with your ledger's figure.",
                '1 cell filled from your ledger earlier will be updated to match it now.',
                'Across 3 categories.',
            ]);
        expect(describeFill({ months: [3], cells: 0, cleared: 1, notes: 1, categories: 1, occupied: 0 }))
            .toEqual([
                '1 cell filled from your ledger earlier will be cleared, because your ledger no longer has a total there.',
                'A note written on one of those cells goes with it.',
                'Across 1 category.',
            ]);
        expect(describeFill({ months: [3], cells: 0, occupied: 2 })[0])
            .toBe('Every March figure your ledger covers is already on the worksheet — there is nothing to add.');
        expect(describeFill({ months: [3], cells: 0, occupied: 0 })[0])
            .toBe('Your ledger has no categorized March transactions to add.');
    });
});

describe('copy a month', () => {
    /** mount(), plus the copy button and its modal, with January and February filled. */
    function mountCopy() {
        const mounted = mount();
        bar().insertAdjacentHTML('beforeend', '<button data-months-open="#copyMonthModal" disabled>Copy</button>');
        document.body.insertAdjacentHTML('beforeend', `
            <div class="modal" id="copyMonthModal">
                <form>
                    <h5 class="modal-title"></h5>
                    <select data-copy-from name="from">
                        <option value="1">January 2026</option>
                        <option value="2">February 2026</option>
                    </select>
                    <ul></ul>
                    <div class="alert d-none"></div>
                    <div data-months-fields></div>
                    <button type="submit" disabled></button>
                </form>
            </div>`);
        return mounted;
    }

    const impact = (over = {}) => ({
        year: 2026, from: 2, months: [3], source: 5, cells: 3, replaced: 2, categories: 5, ...over,
    });

    test('it starts from the latest filled month before the selection, and sends it', async () => {
        mountCopy();
        const request = vi.fn().mockResolvedValue(impact());
        initTrackingMonths(document, request);

        heading(3).click();
        document.querySelector('[data-months-open="#copyMonthModal"]').click();
        await vi.waitFor(() => expect(request).toHaveBeenCalled());

        expect(document.querySelector('[data-copy-from]').value).toBe('2');
        expect(request).toHaveBeenCalledWith('/tracking/2026/copy-impact?months[]=3&from=2');
        expect(document.querySelector('#copyMonthModal [type="submit"]').disabled).toBe(false);
    });

    test('changing the source counts again, so the confirm never quotes another month', async () => {
        mountCopy();
        const request = vi.fn()
            .mockResolvedValueOnce(impact())
            .mockResolvedValueOnce(impact({ from: 1, cells: 0, replaced: 0 }));
        initTrackingMonths(document, request);

        heading(3).click();
        document.querySelector('[data-months-open="#copyMonthModal"]').click();
        await vi.waitFor(() => expect(request).toHaveBeenCalledTimes(1));

        const from = document.querySelector('[data-copy-from]');
        from.value = '1';
        from.dispatchEvent(new Event('change'));
        await vi.waitFor(() => expect(request).toHaveBeenCalledTimes(2));

        expect(request).toHaveBeenLastCalledWith('/tracking/2026/copy-impact?months[]=3&from=1');
        await vi.waitFor(() => expect(document.querySelector('#copyMonthModal [type="submit"]').disabled).toBe(true));
    });

    test('the default skips the months being copied onto', () => {
        expect(defaultSource([1, 2, 5], [3, 4])).toBe(2);
        expect(defaultSource([5, 6], [3])).toBe(6);
        expect(defaultSource([3], [3])).toBe(3);
    });

    test('what it replaces is said apart from what it writes', () => {
        expect(describeCopy(impact())).toEqual([
            '3 empty cells will be filled in from February.',
            "2 figures already on the worksheet will be replaced with February's.",
            '5 categories in all, marked as estimates.',
        ]);
        expect(describeCopy(impact({ cells: 0, replaced: 0 }))[0])
            .toBe('March already matches February — there is nothing to change.');
        expect(describeCopy(impact({ source: 0 }))[0])
            .toBe('February holds no figures — there is nothing to copy.');
    });
});
