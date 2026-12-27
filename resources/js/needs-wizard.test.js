import { beforeEach, describe, expect, it } from 'vitest';
import { initNeedsWizard } from './needs-wizard';

function page(rows = '') {
    document.body.innerHTML = `
        <form>
            <input type="hidden" name="rows[0][name]" value="Final expenses">
            <div data-wizard-rows data-next-row="4">${rows || '<p data-wizard-empty>Nothing to suggest</p>'}</div>
            <template data-wizard-row-template>
                <div class="wizard-row">
                    <input type="checkbox" name="rows[__i__][checked]" id="row__i__check" checked>
                    <label for="row__i__check">Include this</label>
                    <input type="text" name="rows[__i__][name]" id="row__i__name">
                </div>
            </template>
            <button type="button" data-wizard-add-row>Add a row</button>
        </form>`;
    initNeedsWizard();
}

const add = () => document.querySelector('[data-wizard-add-row]').click();

describe('needs-wizard', () => {
    beforeEach(() => page());

    it('adds a row under a key no other step is using, and a new one each time', () => {
        add();
        add();

        const names = [...document.querySelectorAll('.wizard-row input[type="text"]')].map((el) => el.name);
        expect(names).toEqual(['rows[4][name]', 'rows[5][name]']);
        expect(document.querySelector('label[for="row4check"]')).not.toBeNull();
        expect(document.activeElement.name).toBe('rows[5][name]');
    });

    it('drops the nothing-to-suggest line once there is a row', () => {
        add();
        expect(document.querySelector('[data-wizard-empty]')).toBeNull();
    });

    it('does nothing on a page without the setup', () => {
        document.body.innerHTML = '';
        expect(() => initNeedsWizard()).not.toThrow();
    });
});
