import { apiFetch } from './api.js';

/**
 * The close-out dialogs: finishing a savings goal, and marking a debt paid off.
 *
 * One module for both, because they ask the same three questions in a different
 * order and a second copy would eventually answer one of them differently. They
 * share a `data-closeout-*` contract rather than ids, so neither page's markup
 * is reachable from here by name — the page-module rule's own lesson, where a
 * guard on `#planModal` found the insurance page's modal and took four unrelated
 * `window.*` helpers down with it.
 *
 * Two things are deliberate.
 *
 * **The preview is fetched, never computed here.** The arithmetic is only
 * subtraction, so doing it in the browser would work right up until the service
 * grew a rule this file did not know about — and the figures a reader confirms
 * have to be the figures the commit writes. It is the POST /debts/requirement
 * arrangement: one endpoint, lenient about half-filled forms, debounced.
 *
 * **Nothing here submits.** The form is a `data-modal-form`, so modal-form.js
 * owns the POST and the error painting; this module only keeps the fields
 * coherent and draws what comes back.
 */

const DEBOUNCE_MS = 250;

export function initCloseout(root = document) {
    root.querySelectorAll('[data-closeout]').forEach(wire);
}

function wire(form) {
    const kind = form.dataset.closeout; // 'goal' | 'debt'
    const modal = form.closest('.modal');
    if (!modal) return;

    const els = {
        subject: form.querySelector('[data-closeout-subject]'),
        amount: form.querySelector('[data-closeout-amount]'),
        amountField: form.querySelector('[data-closeout-amount-field]'),
        debt: form.querySelector('[data-closeout-debt]'),
        debtField: form.querySelector('[data-closeout-debt-field]'),
        goal: form.querySelector('[data-closeout-goal]'),
        timing: form.querySelector('[data-closeout-timing]'),
        leftoverField: form.querySelector('[data-closeout-leftover-field]'),
        preview: form.querySelector('[data-closeout-preview]'),
        lines: form.querySelector('[data-closeout-lines]'),
        notes: form.querySelector('[data-closeout-notes]'),
        asset: form.querySelector('[data-closeout-asset]'),
        outcomes: [...form.querySelectorAll('[data-closeout-outcome]')],
    };

    // What the record held when the modal opened, so "spent it all" and the
    // leftover can be worked out without asking the server on every keystroke.
    let held = 0;

    // "Nothing" zeroes the amount, so leaving it has to put back what was
    // there — otherwise the zero survives into "spent", the whole balance reads
    // as a leftover, and the leftover picker appears where it never was.
    let lastOutcome = 'spent';
    let amountBeforeNone = null;

    modal.addEventListener('show.bs.modal', (event) => {
        const trigger = event.relatedTarget;
        if (!trigger) return;

        const id = trigger.dataset[kind === 'goal' ? 'goalId' : 'debtId'];
        const name = trigger.dataset[kind === 'goal' ? 'goalName' : 'debtName'];
        held = Number(trigger.dataset[kind === 'goal' ? 'goalSaved' : 'debtOwed'] || 0);

        // The action and the preview URL are per record, so they are templated
        // into the form once rather than one modal being rendered per row —
        // a page of thirty debts would otherwise carry thirty dialogs.
        form.action = form.dataset.actionTemplate.replace('__ID__', id);
        form.dataset.previewUrl = form.dataset.previewTemplate.replace('__ID__', id);

        if (els.subject) els.subject.textContent = name;
        if (els.amount) els.amount.value = held.toFixed(2);

        // A loan that paid for a home or car says what becomes of it, which is
        // nothing: the asset is its own record (the asset rule). The sentence
        // is composed server-side on the row; this only shows it.
        if (els.asset) {
            const note = trigger.dataset.debtAssetNote || '';
            els.asset.textContent = note;
            els.asset.hidden = note === '';
        }

        // A reopened dialog must not inherit the last record's answers.
        if (els.debt) els.debt.value = '';
        if (els.goal) els.goal.value = '';
        els.outcomes.forEach((input) => { input.checked = input.value === 'spent'; });
        form.querySelectorAll('[data-closeout-paid]').forEach((input) => {
            input.checked = input.value === '1';
        });
        lastOutcome = 'spent';
        amountBeforeNone = null;

        syncFields();
        schedulePreview();
    });

    /**
     * Show only the fields the chosen outcome has anything to say about.
     *
     * The timing question is the one that matters: it appears only when a debt
     * is named, because that is the only branch with a counterparty to settle
     * with. A goal spent on its own purpose writes no follow-up whatever the
     * answer would have been, so asking would be collecting an answer nothing
     * reads. The debt-side dialog always has one, which is why its fieldset
     * carries no d-none to begin with.
     *
     * Hidden fields are also **disabled**, not merely hidden: a `required`
     * control that is invisible and enabled makes the form permanently
     * un-submittable and Save reads as dead — the ongoing-goal checkbox rule's
     * exact failure, and disabled controls are omitted from FormData natively,
     * which is what keeps the payload free of a debt the reader deselected.
     */
    function syncFields() {
        const outcome = els.outcomes.find((input) => input.checked)?.value ?? 'spent';
        const namesDebt = kind === 'debt' || outcome === 'debt';

        toggle(els.debtField, els.debt, outcome === 'debt');
        toggle(els.amountField, els.amount, outcome !== 'none');
        toggle(els.timing, null, namesDebt);

        if (els.timing) {
            form.querySelectorAll('[data-closeout-paid]').forEach((input) => {
                input.disabled = !namesDebt;
            });
        }

        if (els.amount && outcome !== lastOutcome) {
            if (outcome === 'none') {
                amountBeforeNone = els.amount.value;
                els.amount.value = '0.00';
            } else if (lastOutcome === 'none') {
                els.amount.value = amountBeforeNone ?? held.toFixed(2);
            }
        }
        lastOutcome = outcome;

        // The leftover picker is only worth showing once there is a leftover to
        // move, which depends on the amount — so it is re-evaluated here rather
        // than only on the outcome.
        const leftover = Math.max(0, held - Number(els.amount?.value || 0));
        toggle(els.leftoverField, els.leftoverField?.querySelector('select'), leftover > 0.005);
    }

    function toggle(field, control, on) {
        if (!field) return;
        field.classList.toggle('d-none', !on);
        if (control) control.disabled = !on;
    }

    let timer = null;
    let token = 0;

    function schedulePreview() {
        window.clearTimeout(timer);
        timer = window.setTimeout(runPreview, DEBOUNCE_MS);
    }

    /**
     * Drop a pending preview and discard any answer still in flight.
     *
     * Needed on **submit**, which is not obvious and was found by driving the
     * page: the last keystroke or picker change leaves a debounced request
     * scheduled, the reader presses the button inside the debounce window, and
     * the preview then fires against a record the commit has just closed. The
     * endpoint correctly 404s a closed record, so nothing breaks — but every
     * successful close-out printed a red console error, which is exactly how a
     * real error later becomes invisible.
     *
     * Also on hide, where the request is simply one nobody will read.
     */
    function cancelPreview() {
        window.clearTimeout(timer);
        token++;
    }

    async function runPreview() {
        if (!form.dataset.previewUrl || !els.preview) return;

        const params = new URLSearchParams();
        params.set('amount', els.amount?.disabled ? '0' : (els.amount?.value || '0'));
        if (els.debt && !els.debt.disabled && els.debt.value) params.set('debt_id', els.debt.value);
        if (els.goal && els.goal.value) params.set('goal_id', els.goal.value);

        // Whether a follow-up is written turns on this answer alone, and the
        // server reads a missing one as "not yet". Disabled means the question
        // was not asked, so there is no answer to send.
        const paid = [...form.querySelectorAll('[data-closeout-paid]')]
            .find((input) => input.checked && !input.disabled);
        if (paid) params.set('already_paid', paid.value);

        const leftoverSelect = els.leftoverField?.querySelector('select');
        if (leftoverSelect && !leftoverSelect.disabled && leftoverSelect.value) {
            params.set('leftover_to', leftoverSelect.value);
        }

        // Last token wins: a reader typing an amount fires several of these and
        // the responses are free to arrive out of order — the same guard the
        // goal modal's target estimate already uses.
        const mine = ++token;

        try {
            const data = await apiFetch(`${form.dataset.previewUrl}?${params}`);
            if (mine !== token) return;
            draw(data);
        } catch {
            // A failed preview hides the box rather than showing a stale one. The
            // reader still has the fields and the server still validates on POST;
            // what must not happen is a confirm quoting figures from a request
            // that did not succeed.
            els.preview.hidden = true;
        }
    }

    function draw(data) {
        els.lines.replaceChildren();

        data.lines.forEach((line) => {
            const li = document.createElement('li');
            // textContent throughout: a goal or debt name is user input and
            // reaches this module through JSON.
            li.textContent = `${line.label}: ${money(line.from)} → ${money(line.to)}`;
            els.lines.append(li);
        });

        const notes = [];

        if (data.links_released.length > 0) {
            notes.push(
                `It stops tracking ${listed(data.links_released)} — the balance is frozen at today's figure, `
                + 'and re-linking is something you would do by hand.',
            );
        }

        if (Number(data.leftover) > 0 && !data.leftover_to) {
            notes.push(`${money(data.leftover)} is left over and stays where it is.`);
        }

        if (data.freed_payment !== null && Number(data.freed_payment) > 0) {
            notes.push(`${money(data.freed_payment)} a month stops being reserved for it.`);
        }

        notes.push(data.writes_follow_up
            ? 'One follow-up goes on your list until the payment goes out.'
            : data.no_follow_up_reason);

        els.notes.textContent = notes.filter(Boolean).join(' ');
        els.preview.hidden = data.lines.length === 0;
    }

    // Bubbles from the form before modal-form.js's delegated handler takes the
    // submit over, so the pending request is dropped either way — whether that
    // module posts it or the browser does.
    form.addEventListener('submit', cancelPreview);
    modal.addEventListener('hide.bs.modal', cancelPreview);

    form.addEventListener('change', () => { syncFields(); schedulePreview(); });
    form.addEventListener('input', (event) => {
        if (event.target === els.amount) { syncFields(); schedulePreview(); }
    });
}

/**
 * The reader's own currency, from the browser rather than the server: x-money
 * does not run here, and a hardcoded `$` would be wrong for anybody the app is
 * not yet wrong for.
 */
function money(plain) {
    return Number(plain).toLocaleString(undefined, { style: 'currency', currency: 'USD' });
}

function listed(names) {
    return names.length === 1
        ? names[0]
        : `${names.slice(0, -1).join(', ')} and ${names[names.length - 1]}`;
}
