// The sign-in prompt's answers (docs/prompt-rules.md): later and dismiss drop the
// card at once, and the prompt's own link waits for its write before following.

import { afterEach, beforeAll, beforeEach, describe, expect, test, vi } from 'vitest';

vi.mock('./api', () => ({ apiFetch: vi.fn() }));

import { apiFetch } from './api';
import { initPrompts } from './prompts';

beforeAll(() => {
    initPrompts();
});

beforeEach(() => {
    apiFetch.mockResolvedValue({});
    document.body.innerHTML = `
        <div data-prompt="welcome">
            <a id="cta" href="/help/getting-started" data-prompt-action="acted">Read</a>
            <button id="later" data-prompt-action="later">Later</button>
            <button id="dismiss" data-prompt-action="dismiss">Dismiss</button>
        </div>
    `;
});

afterEach(() => {
    document.body.innerHTML = '';
    vi.restoreAllMocks();
    apiFetch.mockReset();
});

function click(el, init = {}) {
    const event = new MouseEvent('click', { bubbles: true, cancelable: true, button: 0, ...init });
    el.dispatchEvent(event);
    return event;
}

describe('sign-in prompt answers', () => {
    test.each(['later', 'dismiss'])('%s removes the card and sends the answer', (action) => {
        click(document.getElementById(action));

        expect(document.querySelector('[data-prompt]')).toBeNull();
        expect(apiFetch).toHaveBeenCalledWith('/prompts/welcome', { method: 'PUT', body: { action } });
    });

    test('the link waits for its answer, then follows', async () => {
        const assign = vi.fn();
        vi.spyOn(window, 'location', 'get').mockReturnValue({ assign });

        const event = click(document.getElementById('cta'));

        expect(event.defaultPrevented).toBe(true);
        expect(apiFetch).toHaveBeenCalledWith('/prompts/welcome', { method: 'PUT', body: { action: 'acted' } });
        await vi.waitFor(() => expect(assign).toHaveBeenCalledWith(expect.stringContaining('/help/getting-started')));
    });

    test('the link is followed even when its answer fails', async () => {
        apiFetch.mockRejectedValue(new Error('offline'));
        const assign = vi.fn();
        vi.spyOn(window, 'location', 'get').mockReturnValue({ assign });

        click(document.getElementById('cta'));

        await vi.waitFor(() => expect(assign).toHaveBeenCalled());
    });

    test('a link opened in a new tab is not held back', () => {
        const event = click(document.getElementById('cta'), { ctrlKey: true });

        expect(event.defaultPrevented).toBe(false);
        expect(apiFetch).toHaveBeenCalledOnce();
    });
});

// jsdom has no layout, so the lines the text takes at each width are supplied.
describe('where the buttons sit', () => {
    let row;
    let resize;

    /** Lay the card out at a width where the text beside the buttons takes `lines`. */
    function layOut(width, lines) {
        const body = row.querySelector('[data-prompt-body]');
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
            <div data-prompt="welcome">
                <div class="d-flex flex-column flex-sm-row align-items-sm-center" data-prompt-layout>
                    <p data-prompt-body style="line-height: 20px">Text</p>
                </div>
            </div>
        `;
        row = document.querySelector('[data-prompt-layout]');
        // The click listener is one function, so adding it again is a no-op.
        initPrompts();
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
