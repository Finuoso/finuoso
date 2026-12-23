import { beforeAll, beforeEach, describe, expect, it } from 'vitest';
import { initSubmitOnce } from './submit-once';

describe('submit-once', () => {
    beforeAll(() => initSubmitOnce());

    beforeEach(() => {
        document.body.innerHTML = '<form data-submit-once="Restoring…"><button type="submit">Restore 2 records</button></form>'
            + '<form id="plain"><button type="submit">Save</button></form>';
    });

    function submit(form) {
        const event = new Event('submit', { bubbles: true, cancelable: true });
        form.dispatchEvent(event);
        return event;
    }

    it('sends the first press and stops the second', () => {
        const form = document.querySelector('form');
        const button = form.querySelector('button');

        expect(submit(form).defaultPrevented).toBe(false);
        expect(button.disabled).toBe(true);
        expect(button.textContent).toBe('Restoring…');
        expect(submit(form).defaultPrevented).toBe(true);
    });

    it('leaves other forms, and a submit something else stopped, alone', () => {
        const plain = document.getElementById('plain');
        submit(plain);
        expect(plain.querySelector('button').disabled).toBe(false);

        const form = document.querySelector('form');
        const event = new Event('submit', { bubbles: true, cancelable: true });
        form.addEventListener('submit', (e) => e.preventDefault(), { once: true });
        form.dispatchEvent(event);
        expect(form.querySelector('button').disabled).toBe(false);
    });

    it('works again when the Back button brings the page back', () => {
        const form = document.querySelector('form');
        submit(form);

        window.dispatchEvent(Object.assign(new Event('pageshow'), { persisted: true }));

        expect(form.querySelector('button').disabled).toBe(false);
        expect(form.querySelector('button').textContent).toBe('Restore 2 records');
        expect(submit(form).defaultPrevented).toBe(false);
    });
});
