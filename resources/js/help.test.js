// The help dialog.
//
// Same standing as explain.test.js: the PHP suite renders the Blade this module
// drives and never runs a line of it, so this file is the only cover these
// branches have. Three things here are genuinely only testable from this side —
// that a failed fetch does not poison the cache, that the footer's page link
// tracks the topic currently shown, and that a topic has no parameters and so is
// cached on its bare key.

import { beforeEach, describe, expect, test, vi } from 'vitest';
import { createHelp, initHelp } from './help';

const showToast = vi.fn();
vi.mock('./toast', () => ({ showToast: (...args) => showToast(...args) }));

const show = vi.fn();

function payload(overrides = {}) {
    return {
        key: 'getting-started',
        title: 'Getting started',
        summary: 'What Finuoso is, and the order to set it up in.',
        category: 'getting-started',
        body: '<h2>1. Set up your categories</h2>\n<p>Categories are the rows.</p>',
        url: '/help/getting-started',
        cta: { label: 'Set up categories', url: '/budget' },
        related: [{ key: 'budget-planner', title: 'The budget planner', url: '/help/budget-planner' }],
        ...overrides,
    };
}

function mount(html = '') {
    document.body.innerHTML = `
        <div class="modal" id="helpModal">
            <h5 id="helpModalTitle">Help</h5>
            <div id="helpModalBody"></div>
            <a id="helpModalPageLink" href="#">Open the full page</a>
        </div>
        ${html}
    `;

    // jsdom has no Bootstrap. The module only asks for an instance and calls
    // show() on it, which is the whole of its dependency.
    window.bootstrap = { Modal: { getOrCreateInstance: () => ({ show }) } };
}

// initHelp delegates from `document`, which survives the body being wiped
// between tests, so each instance is disposed or the next test is answered by
// every listener before it.
let live = null;

function start(fetcher) {
    live = initHelp(fetcher);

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
    test('draws the summary, the article and the call to action', async () => {
        mount();
        const help = createHelp({
            modal: document.getElementById('helpModal'),
            body: document.getElementById('helpModalBody'),
            title: document.getElementById('helpModalTitle'),
            pageLink: document.getElementById('helpModalPageLink'),
        }, async () => payload());

        await help.open('getting-started');

        const body = document.getElementById('helpModalBody');
        expect(document.getElementById('helpModalTitle').textContent).toBe('Getting started');
        expect(body.querySelector('.help-summary').textContent).toContain('the order to set it up in');
        expect(body.querySelector('.help-article h2').textContent).toBe('1. Set up your categories');
        expect(body.querySelector('.help-cta').getAttribute('href')).toBe('/budget');
        expect(show).toHaveBeenCalled();
    });

    test('the footer link points at the topic on screen', async () => {
        mount();
        start(async (key) => payload({ key, url: `/help/${key}` }));

        document.body.insertAdjacentHTML('beforeend', '<button data-help="budget-planner">Help</button>');
        document.querySelector('[data-help]').click();
        await vi.waitFor(() => expect(show).toHaveBeenCalled());

        expect(document.getElementById('helpModalPageLink').getAttribute('href')).toBe('/help/budget-planner');
    });

    test('a topic with no cta draws none', async () => {
        mount();
        const help = createHelp({
            modal: document.getElementById('helpModal'),
            body: document.getElementById('helpModalBody'),
            title: document.getElementById('helpModalTitle'),
            pageLink: document.getElementById('helpModalPageLink'),
        }, async () => payload({ cta: null }));

        await help.open('getting-started');

        expect(document.querySelector('.help-cta')).toBeNull();
    });

    test('related topics refetch in place rather than navigating', async () => {
        mount();
        const fetcher = vi.fn(async (key) => payload({ key, title: key, url: `/help/${key}` }));
        const help = createHelp({
            modal: document.getElementById('helpModal'),
            body: document.getElementById('helpModalBody'),
            title: document.getElementById('helpModalTitle'),
            pageLink: document.getElementById('helpModalPageLink'),
        }, fetcher);

        await help.open('getting-started');
        await document.querySelector('.help-related .explain-related-link').click();
        await vi.waitFor(() => expect(fetcher).toHaveBeenCalledTimes(2));

        expect(fetcher).toHaveBeenLastCalledWith('budget-planner');
    });
});

describe('delegation', () => {
    test('a data-help button opens its topic', async () => {
        mount('<button data-help="budget-planner">What is this?</button>');
        const fetcher = vi.fn(async (key) => payload({ key }));
        start(fetcher);

        document.querySelector('[data-help]').click();
        await vi.waitFor(() => expect(show).toHaveBeenCalled());

        expect(fetcher).toHaveBeenCalledWith('budget-planner');
    });

    test('markup arriving after init is still served', async () => {
        mount();
        start(async (key) => payload({ key }));

        document.body.insertAdjacentHTML('beforeend', '<button data-help="retirement">Help</button>');
        document.querySelector('[data-help]').click();

        await vi.waitFor(() => expect(show).toHaveBeenCalled());
    });

    test('initHelp returns null when the layout rendered no dialog', () => {
        document.body.innerHTML = '<button data-help="retirement">Help</button>';

        expect(initHelp(vi.fn())).toBeNull();
    });
});

describe('caching', () => {
    test('the same topic is fetched once', async () => {
        mount();
        const fetcher = vi.fn(async (key) => payload({ key }));
        const help = createHelp({
            modal: document.getElementById('helpModal'),
            body: document.getElementById('helpModalBody'),
            title: document.getElementById('helpModalTitle'),
            pageLink: document.getElementById('helpModalPageLink'),
        }, fetcher);

        await help.open('getting-started');
        await help.open('getting-started');

        expect(fetcher).toHaveBeenCalledTimes(1);
    });
});

describe('failure', () => {
    test('toasts rather than opening an empty dialog', async () => {
        mount();
        const help = createHelp({
            modal: document.getElementById('helpModal'),
            body: document.getElementById('helpModalBody'),
            title: document.getElementById('helpModalTitle'),
            pageLink: document.getElementById('helpModalPageLink'),
        }, async () => { throw new Error('Could not reach the server.'); });

        await help.open('getting-started');

        expect(show).not.toHaveBeenCalled();
        expect(showToast).toHaveBeenCalledWith('Could not reach the server.', { variant: 'danger' });
        expect(document.getElementById('helpModalBody').innerHTML).toBe('');
    });

    /**
     * The bug this exists for: a rejection cached as the topic's answer replays
     * forever, so a dropped connection permanently breaks one help link until
     * the page is reloaded.
     */
    test('a failed fetch is not cached, so retrying works', async () => {
        mount();
        let attempt = 0;
        const fetcher = vi.fn(async (key) => {
            attempt += 1;
            if (attempt === 1) throw new Error('Network down.');

            return payload({ key });
        });
        const help = createHelp({
            modal: document.getElementById('helpModal'),
            body: document.getElementById('helpModalBody'),
            title: document.getElementById('helpModalTitle'),
            pageLink: document.getElementById('helpModalPageLink'),
        }, fetcher);

        await help.open('getting-started');
        expect(show).not.toHaveBeenCalled();

        await help.open('getting-started');
        expect(show).toHaveBeenCalled();
        expect(fetcher).toHaveBeenCalledTimes(2);
    });
});
