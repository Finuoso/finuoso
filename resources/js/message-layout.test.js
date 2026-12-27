import { afterEach, beforeEach, describe, expect, test, vi } from 'vitest';

import { initMessageLayout } from './message-layout';

// jsdom has no layout, so the lines the text takes at each width are supplied.
describe("where a message's buttons sit", () => {
    let row;
    let resize;

    /** Lay the card out at a width where the text beside the buttons takes `lines`. */
    function layOut(width, lines) {
        const body = row.querySelector('[data-message-body]');
        Object.defineProperty(row, 'clientWidth', { configurable: true, value: width });
        Object.defineProperty(body, 'clientHeight', {
            configurable: true,
            // Stacked, the text has the whole row and is always short.
            get: () => (row.classList.contains('flex-sm-row') ? lines : 1) * 20,
        });
        resize();
    }

    const beside = () => row.classList.contains('flex-sm-row') && row.classList.contains('align-items-sm-center');

    beforeEach(() => {
        vi.stubGlobal('ResizeObserver', class {
            constructor(callback) { resize = callback; }
            observe() {}
        });
        document.body.innerHTML = `
            <div>
                <div class="d-flex flex-column flex-sm-row align-items-sm-center" data-message-layout>
                    <p data-message-body style="line-height: 20px">Text</p>
                </div>
            </div>
        `;
        row = document.querySelector('[data-message-layout]');
        initMessageLayout();
    });

    afterEach(() => vi.unstubAllGlobals());

    test('beside the text at three lines, beneath it at four', () => {
        layOut(900, 3);
        expect(beside()).toBe(true);

        layOut(700, 4);
        expect(row.classList.contains('flex-sm-row')).toBe(false);
        expect(row.classList.contains('align-items-sm-center')).toBe(false);
    });

    test('they stay beneath while it is still too narrow, and return when it widens', () => {
        layOut(700, 4);
        layOut(690, 4);
        expect(beside()).toBe(false);

        layOut(900, 2);
        expect(beside()).toBe(true);
    });
});
