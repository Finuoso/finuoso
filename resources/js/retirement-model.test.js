import { describe, test, expect, beforeEach, vi } from 'vitest';

// The confirm modal is the only thing standing between two dragged handles and
// a write, and none of it is reachable from the PHP suite: the feature tests
// render the markup and never run a line of the module that fills it. What is
// worth pinning is the copy on each branch — an unchanged half must say so
// rather than disappear, a never-set spend must not read as $0, and Confirm
// must be unpressable when nothing would change.

const fetched = vi.fn();

vi.mock('./api', () => ({ apiFetch: (...args) => fetched(...args) }));

const { initRetirementModel } = await import('./retirement-model');

function mount({
    contribution = true,
    committedContribution = '900',
    committedSpend = '5100',
    staged = '',
} = {}) {
    document.body.innerHTML = `
        <form id="modelForm"
              data-model-committed-contribution="${committedContribution}"
              data-model-committed-spend="${committedSpend}">
            ${contribution ? '<input type="hidden" data-curve-contribution value="900">' : ''}
            <input type="hidden" data-curve-spend value="5100">
            <div data-model-estimate hidden>${staged}</div>
            <button type="button" data-model-save disabled>Save these settings</button>
            <button type="button" data-model-reset disabled>Reset</button>
        </form>
        <span data-model-estimate-tag hidden>Not saved yet</span>
        <div id="modelConfirmModal">
            <p data-model-loading>Loading…</p>
            <div data-model-sections hidden>
                <p data-model-contribution-summary></p>
                <ul data-model-contribution-rows></ul>
                <p data-model-spend-summary></p>
                <p data-model-spend-note hidden></p>
            </div>
            <button form="modelForm" data-model-confirm disabled>Save</button>
        </div>
        <a href="/retirement/accounts">Accounts</a>
        <div id="leaveRetirementModal">
            <p data-leave-message></p>
            <button data-leave-confirm>Leave without saving</button>
        </div>
    `;
    initRetirementModel();
}

/**
 * Open the modal and let the mocked fetch settle. A macrotask rather than a
 * couple of microtask ticks: the handler awaits inside a try, so the number of
 * ticks it takes is an implementation detail nothing here should encode.
 */
async function open() {
    document.getElementById('modelConfirmModal')
        .dispatchEvent(new Event('show.bs.modal'));
    await new Promise((resolve) => setTimeout(resolve, 0));
}

const el = (selector) => document.querySelector(selector);

const leaveModal = { show: vi.fn(), hide: vi.fn() };

beforeEach(() => {
    fetched.mockReset();
    leaveModal.show.mockReset();
    leaveModal.hide.mockReset();
    vi.stubGlobal('bootstrap', { Modal: { getOrCreateInstance: () => leaveModal } });
    mount();
});

const preview = (overrides = {}) => ({
    contribution: { changed: true, from: 400, to: 900, rows: [
        { name: 'Roth IRA', current: 400, target: 900 },
    ] },
    spend: { changed: true, from: 4200, to: 5100, clears_derivation: false, source_year: null },
    ...overrides,
});

describe('the confirm preview', () => {
    test('asks for both handles at once', async () => {
        fetched.mockResolvedValue(preview());

        await open();

        expect(fetched).toHaveBeenCalledWith(
            '/retirement/model/preview?retirement_spend_monthly=5100&monthly_contribution=900',
        );
    });

    test('omits the contribution when the page has no accounts', async () => {
        mount({ contribution: false });
        fetched.mockResolvedValue(preview({
            contribution: { changed: false, from: 0, to: null, rows: [] },
        }));

        await open();

        expect(fetched).toHaveBeenCalledWith(
            '/retirement/model/preview?retirement_spend_monthly=5100',
        );
        expect(el('[data-model-contribution-summary]').textContent)
            .toContain('no retirement accounts yet');
    });

    test('lists what each account would receive', async () => {
        fetched.mockResolvedValue(preview());

        await open();

        expect(el('[data-model-contribution-rows]').textContent)
            .toBe('Roth IRA: $400.00 → $900.00');
        expect(el('[data-model-spend-summary]').textContent)
            .toBe("$4,200.00 → $5,100.00 a month, in today's money.");
        expect(el('[data-model-confirm]').disabled).toBe(false);
    });

    // The reason one button is safe to press: the reader is confirming a pair,
    // and a half that vanished would leave them guessing which one they committed.
    test('says an unchanged half is unchanged rather than hiding it', async () => {
        fetched.mockResolvedValue(preview({
            contribution: { changed: false, from: 900, to: 900, rows: [] },
        }));

        await open();

        expect(el('[data-model-contribution-summary]').textContent)
            .toBe('Unchanged at $900.00 a month.');
        expect(el('[data-model-contribution-rows]').childElementCount).toBe(0);
        expect(el('[data-model-confirm]').disabled).toBe(false);
    });

    test('cannot be confirmed when neither half moves', async () => {
        fetched.mockResolvedValue(preview({
            contribution: { changed: false, from: 900, to: 900, rows: [] },
            spend: { changed: false, from: 5100, to: 5100, clears_derivation: false, source_year: null },
        }));

        await open();

        expect(el('[data-model-confirm]').disabled).toBe(true);
    });

    // A null stored spend is "nothing saved yet", which is a different statement
    // from $0 a month and must not render as one — the same distinction
    // retirement_spend_monthly's nullability draws on the server.
    test('a never-set spend is not written as a change from zero', async () => {
        fetched.mockResolvedValue(preview({
            spend: { changed: true, from: null, to: 5100, clears_derivation: false, source_year: null },
        }));

        await open();

        expect(el('[data-model-spend-summary]').textContent)
            .toBe("$5,100.00 a month in today's money, where nothing was saved before.");
    });

    // Committing the slider clears the worksheet's working. The old direct
    // submit did that silently; the point of the modal is that it does not.
    test('names the derivation it is about to discard', async () => {
        fetched.mockResolvedValue(preview({
            spend: { changed: true, from: 4200, to: 5100, clears_derivation: true, source_year: 2025 },
        }));

        await open();

        expect(el('[data-model-spend-note]').hidden).toBe(false);
        expect(el('[data-model-spend-note]').textContent).toContain('2025');
    });

    test('a failed fetch says so and leaves Confirm disabled', async () => {
        fetched.mockRejectedValue(new Error('Session expired.'));

        await open();

        expect(el('[data-model-loading]').textContent).toBe('Session expired.');
        expect(el('[data-model-sections]').hidden).toBe(true);
        expect(el('[data-model-confirm]').disabled).toBe(true);
    });
});

const save = () => el('[data-model-save]');
const reset = () => el('[data-model-reset]');
const tag = () => el('[data-model-estimate-tag]');
const staged = () => el('[data-model-estimate]');

/** Move a handle the way the chart does, and announce it the way the chart does. */
function moveTo({ contribution, spend }) {
    if (contribution !== undefined) el('[data-curve-contribution]').value = String(contribution);
    if (spend !== undefined) el('[data-curve-spend]').value = String(spend);

    document.dispatchEvent(new CustomEvent('retirement:change', {
        detail: { contribution: Number(el('[data-curve-contribution]')?.value ?? 0), spend: Number(el('[data-curve-spend]').value) },
    }));
}

const growthField = (value) => `<input type="hidden" name="spend_growth_pct" value="${value}">`;

/**
 * Every listener here is bound to `document` or `window`, both of which outlive
 * a test, so an instance mounted by an earlier one is still evaluating against
 * its own detached form. That is harmless — each writes only to buttons it
 * captured itself — but it is why these assert on the live document's buttons
 * rather than counting calls.
 */
describe('the pending state', () => {
    test('opens grayed out when both handles sit on what is stored', () => {
        expect(save().disabled).toBe(true);
        expect(reset().disabled).toBe(true);
        expect(tag().hidden).toBe(true);
    });

    test('lights up when either handle leaves its committed figure', () => {
        moveTo({ spend: 5600 });

        expect(save().disabled).toBe(false);
        expect(reset().disabled).toBe(false);
        // The spend moved, but no worksheet was used — dragging a handle plainly
        // moves it, and the tag is for the change that does not look like one.
        expect(tag().hidden).toBe(true);

        moveTo({ spend: 5100 });
        expect(save().disabled).toBe(true);
    });

    test('ignores a difference under half a cent, as the endpoint does', () => {
        moveTo({ spend: 5100.004 });

        expect(save().disabled).toBe(true);
    });

    test('opens pending when no spend has ever been saved', () => {
        mount({ committedSpend: '' });

        // Empty is null, not zero, and saving would write something. Number('')
        // is 0, so reading the attribute as a number would have called this
        // "$5,100 against a stored $0" and been right by accident here and
        // wrong the moment a reader dragged the handle to zero.
        expect(save().disabled).toBe(false);
    });

    // Regression: a never-saved spend used to compare against `null` on every
    // evaluate(), so it read as changed forever and Reset could never settle
    // it, however many times it was pressed — Save/Reset stayed lit and
    // beforeunload stayed armed on a page nobody had touched since resetting.
    test('reset settles a never-saved spend instead of staying pending forever', () => {
        mount({ committedSpend: '' });

        expect(save().disabled).toBe(false);

        // The chart answers `retirement:reset` by putting the handle back to
        // its rendered default and re-announcing `retirement:change` — this is
        // that default landing back on the same figure the field already held.
        document.addEventListener('retirement:reset', () => moveTo({ spend: 5100 }), { once: true });

        reset().click();

        expect(save().disabled).toBe(true);
        expect(reset().disabled).toBe(true);

        // A second Reset must not spuriously reopen pending.
        reset().click();
        expect(save().disabled).toBe(true);
    });

    test('tags the worksheet, and only the worksheet', () => {
        mount({ staged: growthField('2.5') });

        expect(tag().hidden).toBe(false);
        expect(save().disabled).toBe(false);
    });

    test('a staged worksheet is pending even when it lands on the stored figure', () => {
        mount({ staged: growthField('4') });
        moveTo({ spend: 5100 });

        // It still rewrites the rows, the built-at date the staleness rule
        // reads, and the inflation rate — which is why the endpoint counts a
        // staged worksheet as a change whatever the total does.
        expect(save().disabled).toBe(false);
        expect(tag().hidden).toBe(false);
    });

    test('reset throws the worksheet away and tells the chart to follow', () => {
        mount({ staged: growthField('2.5') });

        const seen = [];
        const listener = () => seen.push(staged().children.length);
        document.addEventListener('retirement:reset', listener);

        reset().click();
        document.removeEventListener('retirement:reset', listener);

        // Emptied *before* the event goes out: the chart answers it by applying,
        // which dispatches retirement:change straight back, and that has to see
        // an empty container or the tag would survive its own reset.
        expect(seen).toEqual([0]);
        expect(tag().hidden).toBe(true);
    });

    test('names the inflation rate a staged worksheet would change', async () => {
        mount({ staged: growthField('3.5') });
        fetched.mockResolvedValue(preview({
            spend: {
                changed: true, from: 4200, to: 5100, clears_derivation: false,
                source_year: 2025, from_worksheet: true,
                growth: { changed: true, from: 2.5, to: 3.5 },
            },
        }));

        await open();

        expect(fetched.mock.calls[0][0]).toContain('spend_source=worksheet');
        expect(fetched.mock.calls[0][0]).toContain('spend_growth_pct=3.5');

        const text = el('[data-model-spend-summary]').textContent;
        expect(text).toContain('Worked out from your 2025 spending.');
        // The one thing the worksheet changes that neither handle shows — and
        // the chart behind the modal is still drawn at the old rate, because
        // growth lives inside the basis coefficients.
        expect(text).toContain('Inflation 2.5% → 3.5%');
        expect(el('[data-model-spend-note]').hidden).toBe(true);
    });
});

const link = () => el('a[href="/retirement/accounts"]');

/** The exact click a link produces: a plain, cancelable, primary-button event. */
function click(target, extra = {}) {
    return target.dispatchEvent(new MouseEvent('click', {
        bubbles: true, cancelable: true, button: 0, ...extra,
    }));
}

/**
 * Mount, and answer whether the browser would let *this* page go without its
 * own prompt. The handler is called directly, since `window` still carries the
 * one every earlier test's page left behind.
 */
function mountForLeaving(options) {
    const listen = vi.spyOn(window, 'addEventListener');
    mount(options);
    const guard = listen.mock.calls.find(([type]) => type === 'beforeunload')[1];
    listen.mockRestore();

    return () => {
        const event = new Event('beforeunload', { cancelable: true });
        guard(event);

        return !event.defaultPrevented;
    };
}

// The browser's own beforeunload prompt cannot be given real copy — every
// browser substitutes its own fixed, generic text over any custom message.
// A click on one of this app's own links never has to leave the app, so it
// is intercepted instead, with a message that names what is actually
// pending rather than repeating the browser's guess.
describe('the leave guard', () => {
    test('does not intercept a link when nothing is pending', () => {
        const notCanceled = click(link());

        expect(notCanceled).toBe(true);
        expect(leaveModal.show).not.toHaveBeenCalled();
    });

    // Save is lit here, since it would write the default, but walking away from
    // a default nobody chose loses nothing. Every exit used to raise the prompt.
    test('lets an untouched page go when no spend has ever been saved', () => {
        const leaving = mountForLeaving({ committedSpend: '' });

        expect(save().disabled).toBe(false);
        expect(click(link())).toBe(true);
        expect(leaveModal.show).not.toHaveBeenCalled();
        expect(leaving()).toBe(true);

        moveTo({ spend: 5600 });
        expect(leaving()).toBe(false);
        expect(click(link())).toBe(false);

        moveTo({ spend: 5100 });
        expect(leaving()).toBe(true);
    });

    test('intercepts a link click while pending and names the worksheet', () => {
        mount({ staged: growthField('2.5') });

        const notCanceled = click(link());

        expect(notCanceled).toBe(false);
        expect(leaveModal.show).toHaveBeenCalled();
        expect(el('[data-leave-message]').textContent)
            .toBe("You have a staged spend worksheet that hasn't been saved. Leaving now will discard it.");
    });

    test('names a moved handle when no worksheet is staged', () => {
        moveTo({ spend: 5600 });

        click(link());

        expect(el('[data-leave-message]').textContent)
            .toBe("You have a moved spend amount that hasn't been saved. Leaving now will discard it.");
    });

    test('names both a moved contribution and a staged worksheet together', () => {
        mount({ staged: growthField('2.5') });
        moveTo({ contribution: 950 });

        click(link());

        expect(el('[data-leave-message]').textContent)
            .toBe('You have a staged spend worksheet and a moved contribution amount that '
                + "haven't been saved. Leaving now will discard them.");
    });

    test('ignores a modifier click, letting the browser open a new tab itself', () => {
        moveTo({ spend: 5600 });

        const notCanceled = click(link(), { metaKey: true });

        expect(notCanceled).toBe(true);
        expect(leaveModal.show).not.toHaveBeenCalled();
    });

    test('Leave without saving clears pending and navigates to the clicked link', () => {
        moveTo({ spend: 5600 });
        click(link());

        vi.spyOn(window, 'location', 'get').mockReturnValue({});

        el('[data-leave-confirm]').click();

        expect(leaveModal.hide).toHaveBeenCalled();
        expect(window.location.href).toBe(link().href);

        // Standing down is what stops beforeunload from also firing a second,
        // redundant native prompt on the navigation this button just caused —
        // a second guarded click no longer reopens the modal.
        leaveModal.show.mockClear();
        click(link());
        expect(leaveModal.show).not.toHaveBeenCalled();
    });
});
