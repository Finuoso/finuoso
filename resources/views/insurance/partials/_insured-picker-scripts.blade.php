{{--
    Included *inside* a screen's single script type="module" block, not as its own
    block: module scope is per-script.

    Wired for every .insured-select on the page, so a screen carrying more than
    one picker (the scenario modal, the policy modal) gets it from one place.
--}}
// The "Someone else…" option reveals a name box, which the controller resolves
// with firstOrCreate.
document.querySelectorAll('.insured-select').forEach((select) => {
    const nameInput = select.parentElement.querySelector('.insured-new-name');
    const sync = () => {
        const isNew = select.value === '__new';
        nameInput.classList.toggle('d-none', !isNew);
        nameInput.required = isNew;
        if (!isNew) nameInput.value = '';
        if (isNew) nameInput.focus();
    };
    select.addEventListener('change', sync);
    // Re-opening a modal restores the stored value, so re-sync then too.
    select.closest('.modal')?.addEventListener('shown.bs.modal', sync);
});
