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
