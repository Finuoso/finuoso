// Bills & Subscriptions: the page's two dialogs (docs/bills-rules.md).
//
// Both post through modal-form.js. This module only fills them in from the
// button that opened them, and shows the fields the chosen answer needs. Every
// date on the page is worked out by the server.

export function initBills(root = document) {
    initBillModal(root);
    initDateModal(root);
}

function initBillModal(root) {
    const modal = root.querySelector('#billModal');
    if (!modal) return;

    const form = modal.querySelector('#billForm');
    const storeUrl = form.getAttribute('action');
    // The category and account pickers are left out when there is nothing to pick.
    const set = (id, value) => {
        const field = modal.querySelector(id);
        if (field) field.value = value ?? '';
    };

    const frequency = modal.querySelector('#billFrequency');
    const show = (block, on) => {
        block.classList.toggle('d-none', !on);
        // Disabled as well as hidden: a hidden required field blocks the submit.
        for (const field of block.querySelectorAll('input, select')) field.disabled = !on;
    };
    const secondDay = modal.querySelector('#billSecondDayField');
    const syncSecondDay = () => show(secondDay, frequency.value === 'semimonthly');
    frequency.addEventListener('change', syncSecondDay);

    // A reminder is for a trial, or for what comes less often than monthly.
    const trial = modal.querySelector('#billTrial');
    const remind = modal.querySelector('#billRemind');
    let paycheck = false;
    const syncRemind = () => show(modal.querySelector('#billRemindField'),
        !paycheck && (trial.checked || frequency.selectedOptions[0]?.dataset.seldom === '1'));
    frequency.addEventListener('change', syncRemind);
    trial.addEventListener('change', () => {
        // Somebody saying it is a trial wants to hear before it ends.
        if (trial.checked && remind.value === '') remind.value = '3';
        syncRemind();
    });

    modal.addEventListener('show.bs.modal', (event) => {
        const from = event.relatedTarget?.dataset ?? {};
        paycheck = from.direction === 'in';
        const editing = from.mode === 'edit';

        modal.querySelector('#billModalTitle').textContent = editing ? (paycheck ? 'Edit Paycheck' : 'Edit Bill') : 'Add Bill';
        modal.querySelector('#billMethod').value = editing ? 'PUT' : 'POST';
        form.action = editing ? `${storeUrl}/${from.id}` : storeUrl;

        set('#billName', from.name);
        set('#billMerchant', from.merchant);
        set('#billAmount', from.amount);
        set('#billFrequency', from.frequency || 'monthly');
        set('#billNextDue', from.nextDue);
        set('#billSecondDay', from.secondDay);
        syncSecondDay();
        for (const block of modal.querySelectorAll('[data-bill-only]')) show(block, !paycheck);
        modal.querySelector('[data-paycheck-only]')?.classList.toggle('d-none', !paycheck);
        set('#billEnds', from.ends);
        set('#billCategory', from.category);
        set('#billAccount', from.account);
        set('#billNote', from.note);
        modal.querySelector('#billVaries').checked = from.varies === '1';
        trial.checked = from.trial === '1';
        remind.value = from.remind ?? '';
        syncRemind();

        // A bill that is already paused or ended has these beside it in its list.
        modal.querySelector('#billStop').classList.toggle('d-none', !editing || from.stopped === '1');
        root.querySelector('#billStateForm').action = editing ? `${storeUrl}/${from.id}/state` : '';
        root.querySelector('#billDeleteForm').action = editing ? `${storeUrl}/${from.id}` : '';
    });
}

function initDateModal(root) {
    const modal = root.querySelector('#billDateModal');
    if (!modal) return;

    const form = modal.querySelector('#billDateForm');
    const paidOn = modal.querySelector('#billDatePaidOn');

    const showAnswer = () => {
        const answer = form.querySelector('[name="status"]:checked').value;

        for (const block of modal.querySelectorAll('[data-bill-answers]')) {
            const on = block.dataset.billAnswers.split(' ').includes(answer);
            block.classList.toggle('d-none', !on);
            // Disabled as well as hidden: a hidden required field blocks the
            // submit with nothing on screen to say why.
            for (const field of block.querySelectorAll('input')) field.disabled = !on;
        }
    };

    for (const radio of form.querySelectorAll('[name="status"]')) {
        radio.addEventListener('change', showAnswer);
    }

    modal.addEventListener('show.bs.modal', (event) => {
        const from = event.relatedTarget?.dataset ?? {};

        form.action = from.action;
        const way = from.direction === 'in' ? 'in' : 'out';
        for (const label of modal.querySelectorAll('[data-in]')) label.textContent = label.dataset[way];
        modal.querySelector('#billDateTitle').textContent = from.name;
        modal.querySelector('#billDateDue').textContent = `Due ${from.dueLabel}`;
        modal.querySelector('#billDateAmount').value = from.amount;
        modal.querySelector('#billDateMovedTo').value = from.due;
        // The due date once it has gone by, since that is when most bills are
        // paid; today for one paid early.
        paidOn.value = from.due < paidOn.dataset.today ? from.due : paidOn.dataset.today;
        form.querySelector('[name="status"][value="paid"]').checked = true;
        showAnswer();
    });
}
