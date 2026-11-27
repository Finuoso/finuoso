// The help dialog: what a thing is, rather than how a number was reached.
//
// The shell is rendered once by the layout (components/help-modal.blade.php) and
// this module fills it when a [data-help] link is pressed. Sibling to explain.js
// and deliberately close to it in shape, but the two differ in one way that is
// easy to miss and would be a real bug to copy across: an explanation is cached
// per key *plus its parameters*, because a slider moves and the answer changes.
// A topic has no parameters and never goes stale within a page load, so the
// cache here is keyed on the bare key.
//
// The body is the one place in this app that assigns server HTML to innerHTML.
// It is Markdown rendered by App\Help\HelpParser from a file in resources/help —
// in-repo content, parsed with html_input: escape, so no user input reaches it.
// Everything else is still written with textContent.

import { showToast } from './toast';

/**
 * The dialog's body for one topic.
 *
 * Order is reading order: the one-line summary, then the article. The summary is
 * repeated from the index rather than dropped — a reader arriving from a link
 * beside a form field has not seen it, and it is the sentence that says whether
 * this is the article they wanted.
 */
function render(payload) {
    const frag = document.createDocumentFragment();

    if (payload.summary) {
        const summary = document.createElement('p');
        summary.className = 'help-summary';
        summary.textContent = payload.summary;
        frag.append(summary);
    }

    const article = document.createElement('div');
    article.className = 'help-article';
    article.innerHTML = payload.body;
    frag.append(article);

    if (payload.cta) {
        const cta = document.createElement('a');
        cta.className = 'btn btn-primary help-cta';
        cta.href = payload.cta.url;
        cta.textContent = payload.cta.label;
        frag.append(cta);
    }

    return frag;
}

/**
 * Sibling topics, as quiet footer links that refetch in place.
 *
 * Appended after the article rather than rendered into the footer, because the
 * footer holds the two controls that are always the same — the page link and
 * Close — and a list that grows would push them off a short dialog.
 */
function relatedSection(items, onRelated) {
    const section = document.createElement('div');
    section.className = 'help-related';

    const heading = document.createElement('h6');
    heading.className = 'explain-heading';
    heading.textContent = 'Read next';
    section.append(heading);

    items.forEach((item) => {
        const link = document.createElement('button');
        link.type = 'button';
        link.className = 'btn btn-link explain-related-link';
        link.textContent = item.title;
        link.addEventListener('click', () => onRelated(item.key));
        section.append(link);
    });

    return section;
}

export function createHelp(els, fetchTopic) {
    const { modal, body, title, pageLink } = els;
    const cache = new Map();
    let dialog = null;

    async function load(key) {
        if (!cache.has(key)) {
            cache.set(key, await fetchTopic(key));
        }

        return cache.get(key);
    }

    async function open(key) {
        let payload;

        body.setAttribute('aria-busy', 'true');

        try {
            payload = await load(key);
        } catch (err) {
            // Never an empty dialog — the explain module's rule, for its reason:
            // a reader who pressed a help link and got a blank box cannot tell
            // whether the app failed or the topic is genuinely empty.
            body.setAttribute('aria-busy', 'false');
            // A failed fetch must not poison the cache, or the retry after a
            // dropped connection would replay the rejection forever.
            cache.delete(key);
            showToast(err.message || 'Could not open that help topic.', { variant: 'danger' });

            return;
        }

        title.textContent = payload.title;

        const frag = render(payload);
        if (payload.related?.length) {
            frag.append(relatedSection(payload.related, (next) => open(next)));
        }
        body.replaceChildren(frag);
        body.setAttribute('aria-busy', 'false');
        body.scrollTop = 0;

        if (pageLink) pageLink.href = payload.url;

        dialog ??= window.bootstrap.Modal.getOrCreateInstance(modal);
        dialog.show();
    }

    return { open, forget: () => cache.clear() };
}

/** Wired once from app.js; delegated, so markup arriving later still works. */
export function initHelp(fetchTopic) {
    const modal = document.getElementById('helpModal');

    // The guard is on this module's own element, per the page-module rule. The
    // layout renders it on every authenticated page, so the miss is the guest
    // layout rather than a page that simply carries no links.
    if (!modal) return null;

    const help = createHelp({
        modal,
        body: document.getElementById('helpModalBody'),
        title: document.getElementById('helpModalTitle'),
        pageLink: document.getElementById('helpModalPageLink'),
    }, fetchTopic);

    // One controller so the listener can be dropped together with any future
    // sibling. app.js calls this once and never disposes; the disposer exists
    // because this is delegated from `document`, which outlives a jsdom test's
    // DOM — without it every test in help.test.js would also be answered by the
    // listeners of the ones before it.
    const controller = new AbortController();

    document.addEventListener('click', (e) => {
        const trigger = e.target.closest('[data-help]');
        if (!trigger) return;

        e.preventDefault();
        help.open(trigger.dataset.help);
    }, { signal: controller.signal });

    return { ...help, destroy: () => controller.abort() };
}
