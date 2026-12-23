// ArrowLeft/ArrowRight paging for the Next Steps carousel — the one piece of
// guidance.js that isn't a network round trip, so it's the one worth a test:
// see docs/frontend-rules.md's range-input rule for why this is hand-rolled
// rather than left to Bootstrap's own keyboard handling.

import { afterEach, beforeAll, describe, expect, test, vi } from 'vitest';
import { apiFetch } from './api';
import { initGuidance } from './guidance';

vi.mock('./api', () => ({ apiFetch: vi.fn(() => Promise.resolve({})) }));

beforeAll(() => {
    initGuidance();
});

afterEach(() => {
    document.body.innerHTML = '';
    vi.restoreAllMocks();
});

function carousel() {
    document.body.innerHTML = `
        <div id="c" class="carousel slide next-steps-carousel" tabindex="0">
            <div class="carousel-inner">
                <div class="carousel-item active"><button id="cta">Do it</button></div>
            </div>
        </div>
    `;
    return document.getElementById('c');
}

function press(el, key) {
    el.dispatchEvent(new KeyboardEvent('keydown', { key, bubbles: true, cancelable: true }));
}

describe('carousel keyboard nav', () => {
    test('ArrowRight advances the carousel instance', () => {
        const el = carousel();
        const next = vi.fn();
        window.bootstrap = { Carousel: { getOrCreateInstance: vi.fn(() => ({ next, prev: vi.fn() })) } };

        press(el.querySelector('#cta'), 'ArrowRight');

        expect(window.bootstrap.Carousel.getOrCreateInstance).toHaveBeenCalledWith(el);
        expect(next).toHaveBeenCalledOnce();
    });

    test('ArrowLeft goes back', () => {
        const el = carousel();
        const prev = vi.fn();
        window.bootstrap = { Carousel: { getOrCreateInstance: vi.fn(() => ({ next: vi.fn(), prev })) } };

        press(el.querySelector('#cta'), 'ArrowLeft');

        expect(prev).toHaveBeenCalledOnce();
    });

    test('other keys are left alone', () => {
        const el = carousel();
        const instance = { next: vi.fn(), prev: vi.fn() };
        window.bootstrap = { Carousel: { getOrCreateInstance: vi.fn(() => instance) } };

        press(el.querySelector('#cta'), 'Enter');

        expect(window.bootstrap.Carousel.getOrCreateInstance).not.toHaveBeenCalled();
    });

    test('arrow keys outside a carousel do nothing', () => {
        document.body.innerHTML = '<button id="elsewhere">Hi</button>';
        window.bootstrap = { Carousel: { getOrCreateInstance: vi.fn() } };

        press(document.getElementById('elsewhere'), 'ArrowRight');

        expect(window.bootstrap.Carousel.getOrCreateInstance).not.toHaveBeenCalled();
    });
});

// The Dismiss chooser: one modal per page, filled from whichever nudge's
// Dismiss button opened it, and answering for that nudge.
describe('dismiss chooser', () => {
    function page() {
        document.body.innerHTML = `
            <div data-guidance-nudge="rule-a" id="a">
                <button id="openA" data-guidance-dismiss data-subject="Rule A"
                        data-later-title="Not now — remind me Sep 29" data-later-text="Not now."
                        data-dismiss-title="Got it — hide it for this year" data-dismiss-text="Not for me."></button>
            </div>
            <div data-guidance-nudge="rule-b" id="b">
                <button id="openB" data-guidance-dismiss data-subject="Rule B"
                        data-later-title="Not now — remind me Oct 3" data-later-text="Later B."
                        data-dismiss-title="Got it — don't show this again" data-dismiss-text="Gone B."></button>
            </div>
            <div class="modal" id="guidanceDismissModal">
                <p data-guidance-dismiss-subject></p>
                <button data-guidance-choice="snooze"><span data-choice-title></span><span data-choice-text></span></button>
                <button data-guidance-choice="dismiss"><span data-choice-title></span><span data-choice-text></span></button>
            </div>
        `;
        const hide = vi.fn();
        window.bootstrap = { Modal: { getInstance: vi.fn(() => ({ hide })) } };
        apiFetch.mockClear();
        return { modal: document.getElementById('guidanceDismissModal'), hide };
    }

    function open(modal, opener) {
        const event = new Event('show.bs.modal', { bubbles: true });
        event.relatedTarget = opener;
        modal.dispatchEvent(event);
    }

    const text = (modal, sel) => modal.querySelector(sel).textContent;

    test('it is filled from the button that opened it', () => {
        const { modal } = page();

        open(modal, document.getElementById('openA'));

        expect(text(modal, '[data-guidance-dismiss-subject]')).toBe('Rule A');
        expect(text(modal, '[data-guidance-choice="snooze"] [data-choice-title]')).toBe('Not now — remind me Sep 29');
        expect(text(modal, '[data-guidance-choice="snooze"] [data-choice-text]')).toBe('Not now.');
        expect(text(modal, '[data-guidance-choice="dismiss"] [data-choice-title]')).toBe('Got it — hide it for this year');
        expect(text(modal, '[data-guidance-choice="dismiss"] [data-choice-text]')).toBe('Not for me.');
    });

    test('a row answers for the nudge that opened it, then closes', async () => {
        const { modal, hide } = page();

        open(modal, document.getElementById('openA'));
        open(modal, document.getElementById('openB'));
        modal.querySelector('[data-guidance-choice="dismiss"]').click();
        await Promise.resolve();

        expect(text(modal, '[data-choice-title]')).toBe('Not now — remind me Oct 3');
        expect(apiFetch).toHaveBeenCalledOnce();
        expect(apiFetch).toHaveBeenCalledWith('/guidance/rule-b', { method: 'PUT', body: { action: 'dismiss' } });
        expect(document.getElementById('b')).toBeNull();
        expect(document.getElementById('a')).not.toBeNull();
        expect(hide).toHaveBeenCalledOnce();
    });

    test('later snoozes', async () => {
        const { modal } = page();

        open(modal, document.getElementById('openA'));
        modal.querySelector('[data-guidance-choice="snooze"]').click();
        await Promise.resolve();

        expect(apiFetch).toHaveBeenCalledWith('/guidance/rule-a', { method: 'PUT', body: { action: 'snooze' } });
    });

    test('another modal opening does not touch the chooser', () => {
        const { modal } = page();
        document.body.insertAdjacentHTML('beforeend', '<div class="modal" id="other"></div>');

        open(document.getElementById('other'), document.getElementById('openA'));

        expect(text(modal, '[data-guidance-dismiss-subject]')).toBe('');
    });
});

describe('act in place', () => {
    const settle = () => new Promise((resolve) => setTimeout(resolve));
    let reload;

    function page(confirmAttributes = '') {
        document.body.innerHTML = `
            <div data-guidance-nudge="debt-charges-unmodelled">
                <button id="act" data-guidance-act="debt:4:189.50" ${confirmAttributes}>Use $189.50/mo</button>
            </div>
            <div id="guidanceActModal" class="modal">
                <h5 class="modal-title"></h5>
                <p data-guidance-act-text></p>
                <div class="alert d-none" data-guidance-act-error></div>
                <button data-guidance-act-confirm></button>
            </div>`;
        reload = vi.fn();
        vi.stubGlobal('location', { reload });
        apiFetch.mockReset().mockResolvedValue({});
    }

    const confirming = 'data-confirm-title="Expect it?" data-confirm-text="Dates move later."';

    /** What Bootstrap raises when a data-bs-toggle button opens the dialog. */
    function open() {
        const shown = new Event('show.bs.modal', { bubbles: true });
        shown.relatedTarget = document.getElementById('act');
        document.getElementById('guidanceActModal').dispatchEvent(shown);
    }

    afterEach(() => vi.unstubAllGlobals());

    test('a button with nothing to say first acts on the press, then reloads', async () => {
        page();
        document.getElementById('act').click();
        await settle();

        expect(apiFetch).toHaveBeenCalledWith('/guidance/debt-charges-unmodelled/act', { method: 'POST', body: { token: 'debt:4:189.50' } });
        expect(reload).toHaveBeenCalledOnce();
    });

    test('a button that changes a figure only opens the dialog, which acts', async () => {
        page(confirming);
        document.getElementById('act').click();
        await settle();
        expect(apiFetch).not.toHaveBeenCalled();

        open();
        const confirm = document.querySelector('[data-guidance-act-confirm]');
        expect(confirm.textContent).toBe('Use $189.50/mo');
        expect(document.querySelector('[data-guidance-act-text]').textContent).toBe('Dates move later.');

        confirm.click();
        await settle();
        expect(apiFetch).toHaveBeenCalledOnce();
        expect(reload).toHaveBeenCalledOnce();
    });

    test('a refusal stays in the dialog, and the nudge stays on the page', async () => {
        page(confirming);
        apiFetch.mockRejectedValue(new Error('This suggestion has changed.'));
        open();
        const confirm = document.querySelector('[data-guidance-act-confirm]');
        confirm.click();
        await settle();

        const error = document.querySelector('[data-guidance-act-error]');
        expect(error.classList.contains('d-none')).toBe(false);
        expect(error.textContent).toBe('This suggestion has changed.');
        expect(confirm.disabled).toBe(false);
        expect(reload).not.toHaveBeenCalled();
        expect(document.querySelector('[data-guidance-nudge]')).not.toBeNull();
    });
});
