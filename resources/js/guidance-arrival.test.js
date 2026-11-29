// The arrival rule's browser half: press the marked trigger, put the note (and
// its two hidden fields) inside the form the modal opened, open the section,
// and take the parameters off the address.
//
// Bootstrap is not loaded here, so "the modal opened" is a shown.bs.modal event
// dispatched by hand, the way the trigger's data-api would.

import { afterEach, beforeEach, describe, expect, test, vi } from 'vitest';
import { clearArrivalParams, initGuidanceArrival } from './guidance-arrival';

function page({ focus = 'charges', addHidden = false } = {}) {
    document.body.innerHTML = `
        <button type="button" data-bs-toggle="modal" data-bs-target="#debtModal"
                data-guidance-arrival="${focus}">Edit</button>
        <template id="guidanceArrivalNote">
            <div data-guidance-arrival-note>From your suggestions: <strong>Visa</strong>
                <input type="hidden" name="from_guidance" value="debt-charges-unmodelled">
                <input type="hidden" name="from_guidance_target" value="7">
            </div>
        </template>
        <div class="modal" id="debtModal">
            <form class="modal-content" id="debtForm">
                <div class="modal-body">
                    <input name="name">
                    <div id="chargeSection">
                        <div id="chargeFields" class="d-none"></div>
                        <button type="button" id="chargeAdd" class="${addHidden ? 'd-none' : ''}">Account for ongoing charges</button>
                    </div>
                </div>
            </form>
        </div>`;

    return {
        trigger: document.querySelector('[data-guidance-arrival]'),
        modal: document.getElementById('debtModal'),
        form: document.getElementById('debtForm'),
        add: document.getElementById('chargeAdd'),
        section: document.getElementById('chargeSection'),
    };
}

const shown = (modal) => modal.dispatchEvent(new Event('shown.bs.modal'));
const hidden = (modal) => modal.dispatchEvent(new Event('hidden.bs.modal'));

beforeEach(() => {
    window.history.replaceState(null, '', '/debt-advisor/debts?guidance=debt-charges-unmodelled&target=7&focus=charges&year=2026#top');
    Element.prototype.scrollIntoView = vi.fn();
});

afterEach(() => {
    document.body.innerHTML = '';
});

describe('initGuidanceArrival', () => {
    test('presses the marked trigger, so the page fills the modal itself', () => {
        const { trigger } = page();
        const click = vi.fn();
        trigger.addEventListener('click', click);

        initGuidanceArrival();

        expect(click).toHaveBeenCalledOnce();
    });

    test('puts the note and its hidden fields inside the form once shown', () => {
        const { modal, form } = page();
        initGuidanceArrival();

        expect(modal.querySelector('[data-guidance-arrival-note]')).toBeNull();
        shown(modal);

        // Just above the section it opens, so scrolling there keeps it in view.
        const note = modal.querySelector('[data-guidance-arrival-note]');
        expect(note.nextElementSibling.id).toBe('chargeSection');
        const data = new FormData(form);
        expect(data.get('from_guidance')).toBe('debt-charges-unmodelled');
        expect(data.get('from_guidance_target')).toBe('7');
    });

    test('a focus with no section of its own puts the note atop the body', () => {
        const { modal } = page({ focus: 'closeout' });
        initGuidanceArrival();
        shown(modal);

        const body = modal.querySelector('.modal-body');
        expect(body.firstElementChild.matches('[data-guidance-arrival-note]')).toBe(true);
    });

    test('opens the charge section and pulses it', () => {
        const { modal, add, section } = page();
        const pressed = vi.fn();
        add.addEventListener('click', pressed);

        initGuidanceArrival();
        shown(modal);

        expect(pressed).toHaveBeenCalledOnce();
        expect(section.classList.contains('arrival-pulse')).toBe(true);
        expect(section.scrollIntoView).toHaveBeenCalled();
    });

    test('does not press a disclosure that is already open', () => {
        const { modal, add, section } = page({ addHidden: true });
        const pressed = vi.fn();
        add.addEventListener('click', pressed);

        initGuidanceArrival();
        shown(modal);

        expect(pressed).not.toHaveBeenCalled();
        expect(section.classList.contains('arrival-pulse')).toBe(true);
    });

    test('the note leaves with the modal, so a later save is not credited', () => {
        const { modal, form } = page();
        initGuidanceArrival();
        shown(modal);
        hidden(modal);

        expect(new FormData(form).get('from_guidance')).toBeNull();

        // And a second opening by hand does not bring it back.
        shown(modal);
        expect(modal.querySelector('[data-guidance-arrival-note]')).toBeNull();
    });

    test('takes the arrival parameters off the address and keeps the rest', () => {
        page();
        initGuidanceArrival();

        expect(window.location.search).toBe('?year=2026');
        expect(window.location.hash).toBe('#top');
    });

    test('with no marked trigger it only cleans the address', () => {
        document.body.innerHTML = '<div data-guidance-arrival-strip></div>';

        expect(initGuidanceArrival()).toBeNull();
        expect(window.location.search).toBe('?year=2026');
    });
});

describe('clearArrivalParams', () => {
    test('leaves an ordinary address alone', () => {
        window.history.replaceState(null, '', '/budget?year=2026');
        const spy = vi.spyOn(window.history, 'replaceState');

        clearArrivalParams();

        expect(spy).not.toHaveBeenCalled();
        spy.mockRestore();
    });
});
