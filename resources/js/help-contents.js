// The table of contents beside a help page (components/help-shell).
//
// Showing and hiding it needs nothing here: the toggle is a view-prefs.js
// checkbox, which flips the class and saves the answer. This module's one job is
// that the topic being read is in view inside the panel, which is taller than
// the window once every chapter is listed — opening a topic in the last chapter
// would otherwise show the panel's top and leave the reader to scroll for
// themselves.
//
// The panel is scrolled, never the page: scrollIntoView() would move the window
// as well, away from the top of the article the reader just opened.

// The scrolling list, not the card: the card's heading stays put above it.
const PANEL = '#helpLayout .help-contents-card nav';

/** Centers the current entry in the panel, if the panel is showing one. */
export function revealCurrent(doc = document) {
    const panel = doc.querySelector(PANEL);
    const current = panel?.querySelector('[aria-current="page"]');
    if (!current || !panel.closest('.show-contents')) return;

    panel.scrollTop = Math.max(0, current.offsetTop - panel.clientHeight / 2);
}

/** Wired once from app.js after the DOM is ready. */
export function initHelpContents(win = window) {
    const controller = new AbortController();
    const doc = win.document;

    revealCurrent(doc);

    // view-prefs.js applies the class in its own change listener; the frame
    // waits for that and for the layout it causes, since a hidden panel has no
    // geometry to scroll.
    doc.addEventListener('change', (e) => {
        if (!e.target.closest?.('[data-view-pref="help.show_contents"]')) return;

        win.requestAnimationFrame(() => revealCurrent(doc));
    }, { signal: controller.signal });

    // Delegated from document, which outlives a jsdom test's DOM — the help.js
    // reason for returning a disposer app.js never calls.
    return { destroy: () => controller.abort() };
}
