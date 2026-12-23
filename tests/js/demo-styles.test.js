// What a demo page hides is a list of selectors in app.scss's `body[data-demo]`
// block, and nothing ties one to the markup it names: when a suggestion's Dismiss
// button changed its attribute, the old selector matched nothing and the button
// came back. So the block is compiled as it stands and read against the buttons,
// with each attribute checked against the Blade component that draws it.

import { readFileSync } from 'node:fs';
import { compileString } from 'sass-embedded';
import { afterEach, beforeAll, describe, expect, test } from 'vitest';

const read = (path) => readFileSync(path, 'utf8');
const shown = (selector) => getComputedStyle(document.querySelector(selector)).display !== 'none';

let css;

beforeAll(() => {
    const block = read('resources/css/app.scss').match(/^body\[data-demo\] \{\n[\s\S]*?^\}/m)[0];
    css = compileString(block).css;
});

function page(html, { demo = true } = {}) {
    document.head.innerHTML = `<style>.d-none { display: none !important; } ${css}</style>`;
    document.body.toggleAttribute('data-demo', demo);
    document.body.innerHTML = html;
}

afterEach(() => {
    document.head.innerHTML = '';
    document.body.removeAttribute('data-demo');
    document.body.innerHTML = '';
});

describe('a suggestion on a demo page', () => {
    const buttons = [
        ['data-guidance-act', 'resources/views/components/guidance-cta.blade.php'],
        ['data-guidance-dismiss', 'resources/views/components/guidance-dismiss.blade.php'],
        ['data-guidance-action', 'resources/views/guidance/index.blade.php'],
    ];

    test.each(buttons)('hides the %s button and keeps the link', (attribute, view) => {
        expect(read(view)).toMatch(new RegExp(`^\\s*${attribute}(=|\\s|$)`, 'm'));

        const html = `<div data-guidance-nudge="x"><button ${attribute}="y">Do it</button><a href="/debts">See it</a></div>`;
        page(html);
        expect(shown('button')).toBe(false);
        expect(shown('a')).toBe(true);

        page(html, { demo: false });
        expect(shown('button')).toBe(true);
    });
});

describe('the dashboard on a demo page', () => {
    const dashboard = (widgets, gridClass = '', emptyClass = 'd-none') => `
        <button id="addWidgetBtn">Add widget</button>
        <form id="restoreDefaultsForm"><button>Restore defaults</button></form>
        <button id="editDashboardBtn">Edit</button>
        <div id="dashboardGrid" class="${gridClass}">${widgets}</div>
        <div id="dashboardEmpty" class="${emptyClass}"><button>Add widget</button><form><button>Restore defaults</button></form></div>`;
    const widget = '<div class="dashboard-widget"><button class="widget-configure">Change</button><button class="widget-remove"></button></div>';

    test('offers Edit and remove, and nothing that needs a server', () => {
        page(dashboard(widget, 'editing'));

        expect(shown('#editDashboardBtn')).toBe(true);
        expect(shown('.widget-remove')).toBe(true);
        for (const hidden of ['#addWidgetBtn', '#restoreDefaultsForm', '.widget-configure', '#dashboardEmpty']) {
            expect(shown(hidden), hidden).toBe(false);
        }
    });

    test('says how to get the widgets back as soon as the last one goes', () => {
        page(dashboard('', 'editing'));
        expect(shown('#dashboardEmpty')).toBe(true);
        expect(shown('#dashboardEmpty button')).toBe(false);
        expect(shown('#dashboardEmpty form')).toBe(false);

        // A real page still waits for Done.
        page(dashboard('', 'editing'), { demo: false });
        expect(shown('#dashboardEmpty')).toBe(false);
    });
});
