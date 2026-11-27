// The help pop-out: a help page in a small window of its own, beside the page it
// describes.
//
// Three jobs, one per side of the window boundary plus the bookkeeping that
// joins them:
//
// - In an ordinary tab, every page load notes where the reader is — the last
//   page that was not help, and the first help page opened since — so that
//   popping out can send this tab somewhere useful instead of leaving the same
//   article open twice.
// - The pop-out button (help/_popout-button) opens the window and moves this tab
//   on, by resolveReturn()'s rule.
// - Inside the window (body.help-popout), every help link keeps popout=1 and
//   every other link drives the opener instead, so the window only ever holds
//   help.
//
// sessionStorage rather than the server session, because the session is shared
// by every tab and the question is about *this* one: two tabs on two pages must
// each come back to their own. Every access is guarded — a refused storage costs
// the reader a less useful destination (the landing page), never a broken button.
// See the pop-out rule in docs/help-rules.md.

import { showToast } from './toast';

export const RETURN_KEY = 'finuoso-return-to';
export const ENTRY_KEY = 'finuoso-help-entry';
export const WINDOW_NAME = 'finuoso-help';

// `popup` is the HTML-spec feature asking for a minimal window — no tabs, no
// toolbar, a read-only address bar. Width and height ask for the same thing in
// engines that predate it. No `noopener`: the window needs window.opener to send
// a call to action back here, which COOP same-origin permits between our own
// pages.
const FEATURES = 'popup,width=760,height=900';

export function isHelpPath(pathname) {
    return pathname === '/help' || pathname.startsWith('/help/');
}

/**
 * Where the tab that launched the pop-out goes, so it is not left showing the
 * same article as the window.
 *
 * Back to where the reader was, by default — the page holding the link they
 * followed into help, which is the page the article is beside. Once they have
 * browsed around help instead (the page popped out is not the one they entered
 * on), where they started is just wherever they happened to be when they opened
 * the Help menu, and the topic's own call to action says more about what they
 * are reading. With nothing remembered at all — a bookmark, a refused storage —
 * the landing page.
 */
export function resolveReturn({ current, entry, returnTo, cta }) {
    if (cta && entry && entry !== current) {
        return cta;
    }

    return returnTo || '/';
}

function storage(win) {
    try {
        return win.sessionStorage;
    } catch {
        return null;
    }
}

function read(win, key) {
    try {
        return storage(win)?.getItem(key) ?? null;
    } catch {
        return null;
    }
}

function write(win, key, value) {
    try {
        if (value === null) {
            storage(win)?.removeItem(key);
        } else {
            storage(win)?.setItem(key, value);
        }
    } catch {
        // Remembering is a convenience; the button still works without it.
    }
}

/** A stored URL is only trusted back if it names this site. */
function sameOrigin(win, href) {
    try {
        return new URL(href, win.location.href).origin === win.location.origin;
    } catch {
        return false;
    }
}

/** Notes this page load for resolveReturn(). Never runs inside the pop-out. */
export function rememberPage(win = window) {
    const { pathname, href } = win.location;

    if (!isHelpPath(pathname)) {
        write(win, RETURN_KEY, href);
        write(win, ENTRY_KEY, null);
    } else if (read(win, ENTRY_KEY) === null) {
        write(win, ENTRY_KEY, pathname);
    }
}

function popOut(win, button) {
    const popup = win.open(button.href, WINDOW_NAME, FEATURES);

    if (!popup) {
        // Blocked: this tab stays where it is, since moving it would leave the
        // reader with no help open anywhere.
        showToast('Your browser blocked the help window. Allow pop-ups for this site to use it.', {
            variant: 'danger',
        });

        return;
    }

    popup.focus();

    const returnTo = read(win, RETURN_KEY);

    win.location.assign(resolveReturn({
        current: win.location.pathname,
        entry: read(win, ENTRY_KEY),
        returnTo: returnTo && sameOrigin(win, returnTo) ? returnTo : null,
        cta: button.dataset.popoutReturn || null,
    }));
}

/**
 * Inside the window: help links carry popout=1, so moving between topics keeps
 * the window bare. Rewritten on the href rather than on click so a middle-click
 * or a copied link carries it too, and done here rather than in Blade because
 * most cross-references sit in the rendered Markdown body, where no view helper
 * reaches.
 */
function keepHelpLinksInWindow(win) {
    win.document.querySelectorAll('a[href]').forEach((link) => {
        let url;
        try {
            url = new URL(link.getAttribute('href'), win.location.href);
        } catch {
            return;
        }

        if (url.origin !== win.location.origin || !isHelpPath(url.pathname)) return;

        url.searchParams.set('popout', '1');
        link.href = url.href;
    });
}

/** Inside the window: any other page of ours opens in the tab that launched it. */
function sendOtherLinksToOpener(win, signal) {
    win.document.addEventListener('click', (e) => {
        if (e.defaultPrevented || e.button !== 0 || e.metaKey || e.ctrlKey || e.shiftKey || e.altKey) return;

        const link = e.target.closest('a[href]');
        if (!link) return;

        let url;
        try {
            url = new URL(link.getAttribute('href'), win.location.href);
        } catch {
            return;
        }

        if (url.origin !== win.location.origin || isHelpPath(url.pathname)) return;

        e.preventDefault();

        const opener = win.opener;
        if (opener && !opener.closed) {
            opener.location.assign(url.href);
            opener.focus();
        } else {
            win.open(url.href, '_blank');
        }
    }, { signal });
}

/** Wired once from app.js after the DOM is ready. */
export function initHelpPopout(win = window) {
    const controller = new AbortController();
    const { signal } = controller;

    if (win.document.body.classList.contains('help-popout')) {
        keepHelpLinksInWindow(win);
        sendOtherLinksToOpener(win, signal);
    } else {
        rememberPage(win);

        win.document.addEventListener('click', (e) => {
            const button = e.target.closest('[data-help-popout]');
            if (!button) return;
            // A modified click is the reader asking for a tab of their own; let
            // the link's ordinary behavior have it.
            if (e.button !== 0 || e.metaKey || e.ctrlKey || e.shiftKey || e.altKey) return;

            e.preventDefault();
            popOut(win, button);
        }, { signal });
    }

    // The listeners are delegated from document, which outlives a jsdom test's
    // DOM — the help.js reason for returning a disposer app.js never calls.
    return { destroy: () => controller.abort() };
}
