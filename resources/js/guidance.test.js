// ArrowLeft/ArrowRight paging for the Next Steps carousel — the one piece of
// guidance.js that isn't a network round trip, so it's the one worth a test:
// see docs/frontend-rules.md's range-input rule for why this is hand-rolled
// rather than left to Bootstrap's own keyboard handling.

import { afterEach, beforeAll, describe, expect, test, vi } from 'vitest';
import { initGuidance } from './guidance';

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
