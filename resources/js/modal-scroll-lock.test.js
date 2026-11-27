import { afterEach, beforeAll, beforeEach, describe, expect, it, vi } from 'vitest';
import { initModalScrollLock, releaseModalScrollLock } from './modal-scroll-lock';

// The module keeps its open set and saved offset at module scope, and its
// listeners are delegated from `document`, which outlives every test's DOM —
// so it is initialised once, and each test ends by releasing whatever it left.
describe('modal-scroll-lock', () => {
    beforeAll(() => initModalScrollLock());

    let scrollTo;

    beforeEach(() => {
        document.body.innerHTML = '<div class="modal" id="a"></div><div class="modal" id="b"></div>';
        // jsdom has no layout, so it neither scrolls nor implements scrollTo;
        // the offset is handed in and the restore is observed.
        Object.defineProperty(window, 'scrollY', { value: 300, configurable: true, writable: true });
        scrollTo = vi.fn();
        window.scrollTo = scrollTo;
    });

    afterEach(() => {
        releaseModalScrollLock();
        document.body.className = '';
        document.body.style.top = '';
    });

    const modal = (id) => document.getElementById(id);

    function fire(el, type, { cancel = false } = {}) {
        const event = new Event(type, { bubbles: true, cancelable: true });
        if (cancel) event.preventDefault();
        el.dispatchEvent(event);
    }

    const locked = () => document.body.classList.contains('modal-scroll-lock');

    it('pins the page where it was when a modal shows', () => {
        fire(modal('a'), 'show.bs.modal');

        expect(locked()).toBe(true);
        expect(document.body.style.top).toBe('-300px');
    });

    it('puts the page back instantly, not smoothly, when the last modal is hidden', () => {
        // Bootstrap's reboot sets scroll-behavior: smooth on the root, so a
        // bare scrollTo would animate the page back from the top.
        fire(modal('a'), 'show.bs.modal');
        fire(modal('a'), 'hidden.bs.modal');

        expect(locked()).toBe(false);
        expect(document.body.style.top).toBe('');
        expect(scrollTo).toHaveBeenCalledWith({ top: 300, left: 0, behavior: 'instant' });
    });

    it('holds the lock across a confirm handoff', () => {
        // The second modal's show is dispatched from inside the first's hidden
        // handler, so it reaches the lock before the first's hidden does.
        modal('a').addEventListener('hidden.bs.modal', () => fire(modal('b'), 'show.bs.modal'), { once: true });

        fire(modal('a'), 'show.bs.modal');
        fire(modal('a'), 'hidden.bs.modal');

        expect(locked()).toBe(true);
        expect(scrollTo).not.toHaveBeenCalled();

        fire(modal('b'), 'hidden.bs.modal');

        expect(locked()).toBe(false);
        expect(scrollTo).toHaveBeenCalledTimes(1);
    });

    it('ignores a show that was cancelled, which will never fire hidden', () => {
        fire(modal('a'), 'show.bs.modal', { cancel: true });

        expect(locked()).toBe(false);
    });

    it('does not let a modal torn out of the page hold the lock forever', () => {
        fire(modal('a'), 'show.bs.modal');
        fire(modal('b'), 'show.bs.modal');
        modal('a').remove(); // never fires hidden

        fire(modal('b'), 'hidden.bs.modal');

        expect(locked()).toBe(false);
    });

    it('releases on request before a navigation, and is a no-op when nothing is locked', () => {
        releaseModalScrollLock();
        expect(scrollTo).not.toHaveBeenCalled();

        fire(modal('a'), 'show.bs.modal');
        releaseModalScrollLock();

        expect(locked()).toBe(false);
        expect(scrollTo).toHaveBeenCalledTimes(1);

        // The release also forgot the open modal, so its late hidden is inert.
        fire(modal('a'), 'hidden.bs.modal');
        expect(scrollTo).toHaveBeenCalledTimes(1);
    });

    it('releases on pagehide as a backstop', () => {
        fire(modal('a'), 'show.bs.modal');
        window.dispatchEvent(new Event('pagehide'));

        expect(locked()).toBe(false);
    });
});
