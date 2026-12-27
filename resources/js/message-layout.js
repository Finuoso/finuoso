// Where a message's buttons sit: beside its text while that runs to three lines
// or fewer, beneath it past that (the narrow-width wrapping rule in
// docs/frontend-rules.md). The buttons cannot shrink, so side by side the text
// takes all of the squeeze.
//
// Markup contract:
//   data-message-layout  on the flex row holding the text and the buttons,
//                        rendered with the BESIDE classes on
//   data-message-body    on the text inside it, the lines that are counted

/** Lines the text may take beside the buttons before they move beneath it. */
const MAX_LINES_BESIDE = 3;

/** The side-by-side classes, dropped to leave the plain column a phone gets. */
const BESIDE = ['flex-sm-row', 'align-items-sm-center'];

/** Wired once from app.js. */
export function initMessageLayout() {
    document.querySelectorAll('[data-message-layout]').forEach(watchLayout);
}

/**
 * Lay the message out again whenever its width changes. Width only: moving the
 * buttons changes the height, which would otherwise call this straight back.
 */
function watchLayout(row) {
    let width = null;

    new ResizeObserver(() => {
        if (row.clientWidth === width) return;
        width = row.clientWidth;
        placeButtons(row);
    }).observe(row);
}

/**
 * Always counted side by side, whatever is showing now. Counting the stacked
 * text would find it short, put the buttons back, and find it long again.
 */
function placeButtons(row) {
    const body = row.querySelector('[data-message-body]');

    row.classList.add(...BESIDE);

    const lines = Math.round(body.clientHeight / parseFloat(getComputedStyle(body).lineHeight));
    if (lines > MAX_LINES_BESIDE) row.classList.remove(...BESIDE);
}
