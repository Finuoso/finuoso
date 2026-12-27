{{--
    Included *inside* a screen's single script type="module" block, not as its own
    block: module scope is per-script.

    Wired for every .insured-select on the page, so a screen carrying more than
    one picker (the scenario modal, the policy modal) gets it from one place.
--}}
// "Someone else…" and the people from Your Situation reveal a name box, which the
// controller resolves to a person. The latter bring a name to start from.
document.querySelectorAll('.insured-select').forEach((select) => {
    const nameInput = select.parentElement.querySelector('.insured-new-name');
    const sync = () => {
        const isNew = select.value === '__new';
        nameInput.classList.toggle('d-none', !isNew);
        nameInput.required = isNew;
        if (!isNew) nameInput.value = '';
        if (isNew) nameInput.focus();
    };
    select.addEventListener('change', () => {
        sync();
        if (select.value !== '__new') return;
        nameInput.value = select.selectedOptions[0].dataset.name ?? '';
        nameInput.select();
    });
    // Re-opening a modal restores the stored value, so re-sync then too.
    select.closest('.modal')?.addEventListener('shown.bs.modal', sync);
});
