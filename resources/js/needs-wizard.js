import { initMoneyInputs } from './money-input';

/**
 * "Add a row" on the guided needs analysis (insurance/wizard/kind.blade.php).
 *
 * The server draws every row, this one included: a template holds a blank row
 * with __i__ where its key goes. Cloning it under the next free key is all that
 * happens here, so an added row posts, carries and saves like any other.
 */
export function initNeedsWizard(root = document) {
    const list = root.querySelector('[data-wizard-rows]');
    const template = root.querySelector('[data-wizard-row-template]');
    const button = root.querySelector('[data-wizard-add-row]');
    if (!list || !template || !button) return;

    button.addEventListener('click', () => {
        // The carried rows of the other steps hold keys too, so the count of
        // rows on this screen would land on one of theirs.
        const key = Number(list.dataset.nextRow);
        list.dataset.nextRow = String(key + 1);

        const holder = document.createElement('template');
        holder.innerHTML = template.innerHTML.replaceAll('__i__', String(key));
        const row = holder.content.firstElementChild;

        list.querySelector('[data-wizard-empty]')?.remove();
        list.append(row);
        initMoneyInputs(row);
        row.querySelector('input[type="text"]')?.focus();
    });
}
