// The Overview's "How each total is reached" table, in two small behaviours.
//
// Hover: hovering (or focusing) any cell lights the same estimate level (Low,
// Medium, High, Worst case) under every plan, so one level reads straight
// across the plans. CSS cannot select a column group's matching sibling
// columns, hence a class toggled here. Pure decoration.
//
// One tier at a time: with four levels under every plan the table outgrows a
// narrow screen, and sideways scrolling is a poor way to compare plans. So
// when the table, drawn in full, does not fit its scroller, the tier picker
// appears and the table shows only the chosen level (CSS keys off
// `data-tier`; the plan headings' colspan drops to match). Whether it fits is
// a measurement, not a breakpoint — the same call grid-zoom.js makes — since
// the width needed grows with the number of plans. The measurement is taken
// with every tier showing, or "it fits" would only ever mean "it fits as
// reduced" and the picker would flap. Without JS the full table scrolls.

export function initHealthCompare(root = document) {
    for (const table of root.querySelectorAll('table[data-level-hover]')) {
        initHover(table);
        initTierPicker(table);
    }
}

function initHover(table) {
    const light = (level) => {
        for (const cell of table.querySelectorAll('[data-level]')) {
            cell.classList.toggle('level-hover', level !== null && cell.dataset.level === level);
        }
    };
    const levelOf = (e) => e.target.closest?.('[data-level]')?.dataset.level ?? null;

    table.addEventListener('mouseover', (e) => light(levelOf(e)));
    table.addEventListener('mouseleave', () => light(null));
    table.addEventListener('focusin', (e) => light(levelOf(e)));
    table.addEventListener('focusout', () => light(null));
}

function initTierPicker(table) {
    const scroller = table.closest('.table-responsive');
    const picker = table.closest('.card-body')?.querySelector('[data-tier-picker]');
    const select = picker?.querySelector('select');
    if (!scroller || !select) return;

    const heads = [...table.querySelectorAll('th[colspan]')];
    for (const head of heads) head.dataset.fullSpan = head.getAttribute('colspan');

    const evaluate = () => {
        delete table.dataset.tier;
        for (const head of heads) head.setAttribute('colspan', head.dataset.fullSpan);

        const overflows = scroller.scrollWidth > scroller.clientWidth + 1;
        picker.hidden = !overflows;
        if (!overflows) return;

        table.dataset.tier = select.value;
        for (const head of heads) head.setAttribute('colspan', '1');
    };

    select.addEventListener('change', () => {
        if (table.dataset.tier) table.dataset.tier = select.value;
    });

    evaluate();
    // Watching the scroller's parent, not the table: the table's own width
    // changes with every evaluate(), so observing it would loop.
    if (typeof ResizeObserver !== 'undefined' && scroller.parentElement) {
        new ResizeObserver(evaluate).observe(scroller.parentElement);
    }
}
