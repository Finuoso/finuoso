// The help contents panel keeps the topic being read in view.
//
// jsdom implements no layout, so each entry's offsetTop and the panel's height
// are given by hand.

import { afterEach, describe, expect, test } from 'vitest';
import { initHelpContents, revealCurrent } from './help-contents';

function mount({ open = true, current = true } = {}) {
    document.body.innerHTML = `
        <input type="checkbox" id="toggle" data-view-pref="help.show_contents" ${open ? 'checked' : ''}>
        <div id="helpLayout" class="help-layout ${open ? 'show-contents' : ''}">
            <aside class="help-contents">
                <div class="card help-contents-card">
                    <div class="card-header">Contents</div>
                    <nav class="card-body">
                        <a href="/help/a">A</a>
                        <a href="/help/b" ${current ? 'aria-current="page"' : ''}>B</a>
                    </nav>
                </div>
            </aside>
        </div>`;

    const panel = document.querySelector('.help-contents-card nav');
    Object.defineProperty(panel, 'clientHeight', { value: 400, configurable: true });
    Object.defineProperty(document.querySelector('[href="/help/b"]'), 'offsetTop', { value: 900, configurable: true });

    return panel;
}

let contents;

afterEach(() => {
    contents?.destroy();
    contents = null;
});

describe('revealCurrent', () => {
    test('centers the current topic in the panel', () => {
        const panel = mount();

        revealCurrent();

        expect(panel.scrollTop).toBe(700);
    });

    test('leaves a panel with no current entry alone', () => {
        const panel = mount({ current: false });

        revealCurrent();

        expect(panel.scrollTop).toBe(0);
    });

    test('does nothing while the panel is closed', () => {
        const panel = mount({ open: false });

        revealCurrent();

        expect(panel.scrollTop).toBe(0);
    });
});

describe('initHelpContents', () => {
    test('reveals the current topic again once the panel is opened', () => {
        const panel = mount({ open: false });
        const frames = [];
        contents = initHelpContents({ document, requestAnimationFrame: (fn) => frames.push(fn) });

        // What view-prefs.js does on the same change event.
        document.getElementById('helpLayout').classList.add('show-contents');
        document.getElementById('toggle').dispatchEvent(new Event('change', { bubbles: true }));
        frames.forEach((fn) => fn());

        expect(panel.scrollTop).toBe(700);
    });
});
