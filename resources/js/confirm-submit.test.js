import { beforeEach, afterEach, describe, expect, it, vi } from 'vitest';
import { initConfirmSubmit } from './confirm-submit';

describe('confirm-submit', () => {
    let submitted;

    beforeEach(() => {
        document.body.innerHTML = '';
        submitted = vi.fn();

        // jsdom does not implement form submission and logs "Not implemented"
        // on a real submit, so the listener under test is what we observe
        // instead: it runs after the module's own and only if nothing stopped
        // the event.
        document.addEventListener('submit', submitted);
        initConfirmSubmit();
    });

    afterEach(() => {
        document.removeEventListener('submit', submitted);
        vi.restoreAllMocks();
    });

    function form(attrs = '') {
        document.body.innerHTML = `<form ${attrs}><button type="submit">Go</button></form>`;
        return document.querySelector('form');
    }

    function submit(el) {
        const event = new Event('submit', { bubbles: true, cancelable: true });
        el.dispatchEvent(event);
        return event;
    }

    it('lets a form with no data-confirm through untouched', () => {
        // The overwhelming majority of forms in the app. A delegated listener
        // sees every one of them, so the cheap bail-out matters.
        const confirm = vi.spyOn(window, 'confirm').mockReturnValue(false);

        const event = submit(form());

        expect(confirm).not.toHaveBeenCalled();
        expect(event.defaultPrevented).toBe(false);
    });

    it('asks before submitting a form that carries a message', () => {
        const confirm = vi.spyOn(window, 'confirm').mockReturnValue(true);

        const event = submit(form('data-confirm="Remove this debt?"'));

        expect(confirm).toHaveBeenCalledWith('Remove this debt?');
        expect(event.defaultPrevented).toBe(false);
    });

    it('cancels the submit when the dialog is declined', () => {
        vi.spyOn(window, 'confirm').mockReturnValue(false);

        const event = submit(form('data-confirm="Remove this debt?"'));

        expect(event.defaultPrevented).toBe(true);
    });

    it('stops the event dead so a modal-form handler never runs either', () => {
        // The reason app.js registers this before initModalForms. A form that is
        // both would otherwise be POSTed by the modal-form fetch despite the
        // user having just said no — preventDefault alone does not stop a
        // sibling listener on the same target.
        vi.spyOn(window, 'confirm').mockReturnValue(false);

        submit(form('data-confirm="Remove this debt?" data-modal-form'));

        expect(submitted).not.toHaveBeenCalled();
    });

    it('does not block a non-form submit event', () => {
        // Delegation means anything that bubbles a "submit" reaches us.
        vi.spyOn(window, 'confirm').mockReturnValue(false);

        document.body.innerHTML = '<div data-confirm="Really?"></div>';
        const event = submit(document.querySelector('div'));

        expect(event.defaultPrevented).toBe(false);
    });

    it('treats an empty message as no message rather than asking with a blank dialog', () => {
        const confirm = vi.spyOn(window, 'confirm').mockReturnValue(false);

        const event = submit(form('data-confirm=""'));

        expect(confirm).not.toHaveBeenCalled();
        expect(event.defaultPrevented).toBe(false);
    });
});
