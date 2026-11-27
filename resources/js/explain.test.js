// The "show my math" dialog.
//
// The PHP suite renders the Blade this module drives and never runs a line of
// it, so this file is the only cover these branches have. What is tested here is
// the half no server assertion can reach: which parameters leave the page, what
// happens when the request fails, and that a payload written by another user
// cannot become markup.

import { beforeEach, describe, expect, test, vi } from 'vitest';
import { createExplain, initExplain } from './explain';

const showToast = vi.fn();
vi.mock('./toast', () => ({ showToast: (...args) => showToast(...args) }));

const show = vi.fn();

function payload(overrides = {}) {
    return {
        key: 'retirement.required-pot',
        kind: 'method',
        title: 'The pot you need',
        answer_label: 'Pot needed at retirement',
        answer: '$1,240,000',
        summary: 'We follow your savings month by month.',
        working_heading: 'What we did',
        rows: [
            { label: 'What you plan to spend', value: '$4,200.00 a month', role: 'plain', note: null },
            { label: 'Savings', value: '$90,000.00', role: 'subtract', note: 'Already put by.' },
        ],
        moves_this: 'Saving more moves it.',
        rule_line: null,
        formula: { symbolic: 'a = b − c', substituted: '$1,240,000 = $1,180,000 − $60,000' },
        caveats: ['In today\'s money.'],
        sources: [],
        as_of: null,
        related: [{ key: 'retirement.health', title: 'How your plan is scored' }],
        inputs: {},
        ...overrides,
    };
}

function mount(html = '') {
    document.body.innerHTML = `
        <div class="modal" id="explainModal">
            <h5 id="explainModalTitle">How this is worked out</h5>
            <div id="explainModalBody"></div>
        </div>
        ${html}
    `;

    // jsdom has no Bootstrap. The module only ever asks for an instance and
    // calls show() on it, which is the whole of its dependency.
    window.bootstrap = { Modal: { getOrCreateInstance: () => ({ show }) } };
}

// initExplain delegates from `document`, which survives the body being wiped
// between tests, so each instance is disposed or the next test is answered by
// every listener before it.
let live = null;

function start(fetcher) {
    live = initExplain(fetcher);

    return live;
}

beforeEach(() => {
    showToast.mockClear();
    show.mockClear();
    live?.destroy();
    live = null;
    document.body.innerHTML = '';
});

describe('rendering', () => {
    test('it draws the answer, the working and the formula', async () => {
        mount('<button data-explain="retirement.required-pot">How?</button>');
        start(async () => payload());

        document.querySelector('[data-explain]').click();
        await vi.waitFor(() => expect(show).toHaveBeenCalled());

        const body = document.getElementById('explainModalBody');

        expect(document.getElementById('explainModalTitle').textContent).toBe('The pot you need');
        expect(body.querySelector('.explain-answer').textContent).toBe('$1,240,000');
        expect(body.querySelectorAll('.explain-row')).toHaveLength(2);
        // Always in the DOM: the dialog's own class decides whether it is seen,
        // so flipping the switch costs no round trip.
        expect(body.querySelector('.explain-formula-substituted').textContent)
            .toBe('$1,240,000 = $1,180,000 − $60,000');
    });

    test('only subtractions are signed', async () => {
        mount('<button data-explain="retirement.required-pot">How?</button>');
        start(async () => payload());

        document.querySelector('[data-explain]').click();
        await vi.waitFor(() => expect(show).toHaveBeenCalled());

        const values = [...document.querySelectorAll('.explain-row dd')].map((el) => el.textContent);

        expect(values).toEqual(['$4,200.00 a month', '− $90,000.00']);
    });

    /**
     * A line item's name is user input, and it reaches this module through the
     * insurance receipt. The whole body is built with textContent for that
     * reason, so a name containing markup has to arrive as characters.
     */
    test('a row label is text, never markup', async () => {
        mount('<button data-explain="insurance.needed">How?</button>');
        start(async () => payload({
            rows: [{ label: '<img src=x onerror=alert(1)>', value: '$1.00', role: 'add', note: null }],
        }));

        document.querySelector('[data-explain]').click();
        await vi.waitFor(() => expect(show).toHaveBeenCalled());

        const term = document.querySelector('.explain-row dt');

        expect(term.textContent).toBe('<img src=x onerror=alert(1)>');
        expect(term.querySelector('img')).toBeNull();
    });

    test('a related link refetches in place without closing the dialog', async () => {
        mount('<button data-explain="retirement.required-pot">How?</button>');
        const fetcher = vi.fn(async (key) => payload({ key, title: `Explaining ${key}` }));
        start(fetcher);

        document.querySelector('[data-explain]').click();
        await vi.waitFor(() => expect(show).toHaveBeenCalledTimes(1));

        document.querySelector('.explain-related-link').click();
        // Waiting on the rendered title rather than on the fetch: the fetch
        // resolving is a step short of the body being replaced, and asserting
        // between the two reads the previous explanation.
        await vi.waitFor(() => expect(document.getElementById('explainModalTitle').textContent)
            .toBe('Explaining retirement.health'));

        expect(fetcher).toHaveBeenCalledTimes(2);
        expect(fetcher.mock.calls[1][0]).toBe('retirement.health');
        // The dialog was never closed and reopened — one show for the original
        // open, none for the swap.
        expect(show).toHaveBeenCalledTimes(2);
    });
});

describe('parameters', () => {
    test('declared params are forwarded', async () => {
        mount('<button data-explain="insurance.needed" data-explain-params=\'{"scenario":7}\'>How?</button>');
        const fetcher = vi.fn(async () => payload());
        start(fetcher);

        document.querySelector('[data-explain]').click();
        await vi.waitFor(() => expect(fetcher).toHaveBeenCalled());

        expect(fetcher.mock.calls[0][1]).toEqual({ scenario: 7 });
    });

    /**
     * The live handles are read at open rather than baked into the link, so an
     * explanation opened after a drag describes where the sliders actually are.
     */
    test('live handle positions are read from the page when the dialog opens', async () => {
        mount(`
            <button data-explain="retirement.simulation" data-explain-live="retirement">How?</button>
            <select id="simulationCourse"><option value="current" selected>Current</option></select>
            <input data-curve-contribution value="900">
            <input data-curve-spend value="4200">
        `);
        const fetcher = vi.fn(async () => payload());
        start(fetcher);

        document.querySelector('[data-curve-spend]').value = '5100';
        document.querySelector('[data-explain]').click();
        await vi.waitFor(() => expect(fetcher).toHaveBeenCalled());

        expect(fetcher.mock.calls[0][1]).toEqual({
            course: 'current',
            monthly_contribution: '900',
            // The value at the moment of opening, not the one the page loaded with.
            retirement_spend_monthly: '5100',
        });
    });

    test('a page with no contribution input sends none', async () => {
        mount(`
            <button data-explain="retirement.simulation" data-explain-live="retirement">How?</button>
            <select id="simulationCourse"><option value="current" selected>Current</option></select>
            <input data-curve-spend value="4200">
        `);
        const fetcher = vi.fn(async () => payload());
        start(fetcher);

        document.querySelector('[data-explain]').click();
        await vi.waitFor(() => expect(fetcher).toHaveBeenCalled());

        // Absent rather than zero: the endpoint's nullable rule then falls back
        // to what the accounts actually receive.
        expect(fetcher.mock.calls[0][1]).not.toHaveProperty('monthly_contribution');
    });

    test('a malformed params attribute does not stop the dialog opening', async () => {
        mount('<button data-explain="insurance.needed" data-explain-params="{not json">How?</button>');
        start(async () => payload());

        document.querySelector('[data-explain]').click();
        await vi.waitFor(() => expect(show).toHaveBeenCalled());
    });
});

describe('failure and freshness', () => {
    /**
     * Never an empty dialog. A reader who pressed "how is this worked out?" and
     * got a blank box cannot tell whether the app failed or the answer is
     * genuinely nothing.
     */
    test('a failed request toasts instead of opening an empty dialog', async () => {
        mount('<button data-explain="retirement.health">How?</button>');
        start(async () => {
            throw new Error('Could not work that out.');
        });

        document.querySelector('[data-explain]').click();
        await vi.waitFor(() => expect(showToast).toHaveBeenCalled());

        expect(show).not.toHaveBeenCalled();
        expect(showToast.mock.calls[0][0]).toBe('Could not work that out.');
        expect(document.getElementById('explainModalBody').children).toHaveLength(0);
    });

    test('reopening the same figure does not refetch', async () => {
        mount('<button data-explain="retirement.health">How?</button>');
        const fetcher = vi.fn(async () => payload());
        start(fetcher);

        document.querySelector('[data-explain]').click();
        await vi.waitFor(() => expect(show).toHaveBeenCalledTimes(1));
        document.querySelector('[data-explain]').click();
        await vi.waitFor(() => expect(show).toHaveBeenCalledTimes(2));

        expect(fetcher).toHaveBeenCalledTimes(1);
    });

    /**
     * The chart clears its simulation fan whenever a handle moves, and a cached
     * explanation of that fan is stale for exactly the same reason.
     */
    test('moving a slider drops the cache', async () => {
        mount('<button data-explain="retirement.health">How?</button>');
        const fetcher = vi.fn(async () => payload());
        start(fetcher);

        document.querySelector('[data-explain]').click();
        await vi.waitFor(() => expect(fetcher).toHaveBeenCalledTimes(1));

        document.dispatchEvent(new Event('retirement:change'));

        document.querySelector('[data-explain]').click();
        await vi.waitFor(() => expect(fetcher).toHaveBeenCalledTimes(2));
    });

    test('it does nothing on a page with no dialog', () => {
        document.body.innerHTML = '<button data-explain="retirement.health">How?</button>';

        expect(initExplain(async () => payload())).toBeNull();
    });

    test('createExplain caches per parameter set, not per key', async () => {
        mount();
        const fetcher = vi.fn(async () => payload());
        const explain = createExplain({
            modal: document.getElementById('explainModal'),
            body: document.getElementById('explainModalBody'),
            title: document.getElementById('explainModalTitle'),
        }, fetcher);

        await explain.open('insurance.needed', { year: 2026 });
        await explain.open('insurance.needed', { year: 2031 });

        expect(fetcher).toHaveBeenCalledTimes(2);
    });
});
