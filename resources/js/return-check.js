// The investment half of the retirement forms: the allocation adds up, and the
// return being typed is one a portfolio could actually deliver.
//
// This is the surface that licenses the whole warning. A cataloged rule of
// this family was rejected partly because "there is no moment where the user is
// looking at the number" — for a stored spending history that is true, and for
// a return assumption it is not. This is that moment.
//
// It persuades rather than blocks: the field's own max stays where it was, so
// nothing here prevents a save. A deliberate override is a legitimate thing to
// want, and RetirementReturnOptimisticRule is the backstop for one saved anyway.
//
// **There can be more than one mix on a page.** A strategy states an
// accumulation mix and a drawdown mix, and only the first has a return field
// beside it. So the totals are wired per *group* — the `data-allocation-group`
// the allocation-input component stamps on every share and on its readout — and
// the return check binds to the shares of its own group alone. A group with no
// return field still gets its running total, which is the whole reason the
// totals pass runs before the early return rather than inside it.

/**
 * Trailing zeroes off — these are read in a sentence, not a column.
 */
function rate(value) {
    return `${Number(value.toFixed(4))}%`;
}

/**
 * The shares belonging to one group, or every share on the page when nothing
 * declares a group. The fallback is what keeps a lone fieldset working whether
 * or not it was rendered by the component.
 */
function sharesFor(root, group) {
    const all = Array.from(root.querySelectorAll('[data-allocation-share]'));

    if (!group) return all;

    return all.filter((input) => input.dataset.allocationGroup === group);
}

function sum(shares) {
    return shares.reduce((acc, input) => acc + (Number(input.value) || 0), 0);
}

/**
 * A mix is stated only when something was actually entered. Three blanks sum to
 * zero and mean "not answered", which is not the same as a portfolio holding
 * nothing.
 */
function stated(shares) {
    return shares.some((input) => input.value !== '');
}

/**
 * The running "adds up to 100" line under one fieldset.
 */
function wireTotal(root, total) {
    const shares = sharesFor(root, total.dataset.allocationGroup);

    function refresh() {
        if (!stated(shares)) {
            total.classList.add('d-none');
            total.textContent = '';

            return;
        }

        total.classList.remove('d-none');

        const entered = sum(shares);
        const off = Math.abs(entered - 100) > 0.01;

        total.textContent = off
            ? ` Currently ${Number(entered.toFixed(2))}% — that has to be 100.`
            : ' Adds up to 100.';
        total.classList.toggle('text-danger', off);
    }

    shares.forEach((input) => input.addEventListener('input', refresh));

    // The modal repopulates its fields on show, after this module has wired up,
    // so it says when it is done rather than this guessing.
    total.closest('form')?.addEventListener('allocation:refresh', refresh);

    refresh();
}

export function initReturnCheck(root = document) {
    root.querySelectorAll('[data-allocation-total]').forEach((total) => wireTotal(root, total));

    const field = root.querySelector('[data-return-check]');
    const note = root.querySelector('[data-return-note]');

    if (!field || !note) return;

    const shares = sharesFor(root, field.dataset.allocationGroup);
    const ceiling = Number(field.dataset.ceiling);
    const aggressive = Number(field.dataset.aggressive);
    const original = note.textContent;

    function refresh() {
        const typed = field.value.trim();

        if (typed === '') {
            note.textContent = original;
            note.classList.remove('text-danger', 'text-warning-emphasis');

            return;
        }

        const value = Number(typed);

        if (Number.isNaN(value)) return;

        note.classList.remove('text-danger', 'text-warning-emphasis');

        if (value > ceiling) {
            // The ceiling argument. Not "that seems high" — no mix of the three
            // classes reaches it, which is arithmetic about the app's own model
            // rather than an opinion about the reader's judgment.
            note.textContent = `Nothing here earns that. An all-stock portfolio is assumed to `
                + `return ${rate(ceiling)} a year over decades, and bonds and cash pull that down `
                + `rather than up — so no mix reaches ${rate(value)}. Every figure on the `
                + `retirement page would rest on it.`;
            note.classList.add('text-danger');

            return;
        }

        if (value > aggressive) {
            note.textContent = `Above the ${rate(aggressive)} assumed for the most aggressive mix, `
                + `so this means holding close to nothing but shares for the whole horizon and `
                + `getting the better end of it. Possible, rather than impossible.`;
            note.classList.add('text-warning-emphasis');

            return;
        }

        if (value === 0) {
            note.textContent = 'A zero makes the projection add up your contributions and stop '
                + 'there, so the balance grows by nothing over decades.';
            note.classList.add('text-danger');

            return;
        }

        note.textContent = original;
    }

    field.addEventListener('input', refresh);
    shares.forEach((input) => input.addEventListener('input', refresh));
    field.closest('form')?.addEventListener('allocation:refresh', refresh);

    refresh();
}
