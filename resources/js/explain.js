// "Show my math": the dialog that says how one figure on the page was reached.
//
// The shell is rendered once by the layout (components/explain-modal.blade.php)
// and this module fills it when a [data-explain] link is pressed. Fetching on
// open rather than rendering into the page is what keeps an explanation honest
// on the retirement Overview, whose two sliders recompose their figures live: a
// Bootstrap modal is modal, so the handles cannot move while the dialog is up,
// and the moment it opens is the one instant at which a fetched answer is
// exactly what the reader is looking at. See the explain-modal rule.
//
// Everything is written with textContent. The payload is the app's own, but a
// line item's name is user input that reaches this through the insurance
// receipt, so the module never builds markup from a string.

import { showToast } from './toast';

/**
 * Live handle positions the page is holding, for the explainers that describe a
 * course rather than the stored situation.
 *
 * Read at open rather than baked into the link's data attributes, which would
 * freeze the values the page happened to load with. The names are the ones
 * RetirementController@simulation validates — they are literally read off the
 * hidden inputs that endpoint posts, so the two cannot drift apart.
 */
function liveParams(name, root = document) {
    if (name !== 'retirement') return {};

    const course = root.querySelector('#simulationCourse');
    const contribution = root.querySelector('[data-curve-contribution]');
    const spend = root.querySelector('[data-curve-spend]');

    const params = {};
    if (course?.value) params.course = course.value;
    // Absent rather than zero when the page renders no contribution input — the
    // user has no retirement accounts, and the endpoint's `nullable` rule then
    // falls back to what the accounts actually receive.
    if (contribution?.value) params.monthly_contribution = contribution.value;
    if (spend?.value) params.retirement_spend_monthly = spend.value;

    return params;
}

function paramsFor(trigger) {
    let declared = {};

    if (trigger.dataset.explainParams) {
        try {
            declared = JSON.parse(trigger.dataset.explainParams);
        } catch {
            // A malformed attribute is a bug in a Blade caller, not something
            // the reader can act on: drop it and let the explainer's own
            // defaults answer rather than refusing to open.
            declared = {};
        }
    }

    return { ...declared, ...liveParams(trigger.dataset.explainLive) };
}

function row({ label, value, role, note }) {
    const wrap = document.createElement('div');
    wrap.className = `explain-row explain-row-${role ?? 'plain'}`;

    const term = document.createElement('dt');
    term.textContent = label;

    const amount = document.createElement('dd');
    // Only the subtractions are signed. Marking every addition with a `+` on a
    // list that is mostly additions is noise, and the running convention of a
    // receipt is that a plain figure adds.
    amount.textContent = role === 'subtract' ? `− ${value}` : value;

    wrap.append(term, amount);

    if (note) {
        const hint = document.createElement('p');
        hint.className = 'explain-note';
        hint.textContent = note;
        wrap.append(hint);
    }

    return wrap;
}

function section(title, className) {
    const el = document.createElement('div');
    el.className = className;

    if (title) {
        const heading = document.createElement('h6');
        heading.className = 'explain-heading';
        heading.textContent = title;
        el.append(heading);
    }

    return el;
}

function paragraph(text, className) {
    const el = document.createElement('p');
    el.className = className;
    el.textContent = text;

    return el;
}

/**
 * The dialog's body for one explanation.
 *
 * Order is the reading order and is deliberate: the answer, then one sentence
 * on how it was reached, then the working, then what would change it. A reader
 * who stops after the second line has still been told something true.
 */
function render(payload, onRelated) {
    const frag = document.createDocumentFragment();

    const headline = section(null, 'explain-headline');
    headline.append(paragraph(payload.answer_label, 'explain-answer-label'));
    headline.append(paragraph(payload.answer, 'explain-answer'));
    frag.append(headline);

    frag.append(paragraph(payload.summary, 'explain-summary'));

    if (payload.rows?.length) {
        const working = section(payload.working_heading, 'explain-working');
        const list = document.createElement('dl');
        list.className = 'explain-rows';
        payload.rows.forEach((r) => list.append(row(r)));
        working.append(list);
        frag.append(working);
    }

    if (payload.rule_line) {
        frag.append(paragraph(payload.rule_line, 'explain-rule'));
    }

    if (payload.formula) {
        // Present in the DOM whatever the preference says; the class on the
        // dialog decides whether it is seen. One class, read by CSS as `.x` and
        // `:not(.x)`, so there is no inverted second name and no round trip when
        // the switch is flipped.
        const formula = section('The arithmetic', 'explain-formula');
        formula.append(paragraph(payload.formula.symbolic, 'explain-formula-symbolic'));
        formula.append(paragraph(payload.formula.substituted, 'explain-formula-substituted'));
        frag.append(formula);
    }

    if (payload.moves_this) {
        frag.append(paragraph(payload.moves_this, 'explain-moves'));
    }

    if (payload.caveats?.length) {
        const caveats = section('Worth knowing', 'explain-caveats');
        const list = document.createElement('ul');
        payload.caveats.forEach((text) => {
            const item = document.createElement('li');
            item.textContent = text;
            list.append(item);
        });
        caveats.append(list);
        frag.append(caveats);
    }

    if (payload.sources?.length || payload.as_of) {
        const parts = [];
        if (payload.as_of) parts.push(`Figures as of ${payload.as_of}.`);
        if (payload.sources?.length) parts.push(payload.sources.join(' '));
        frag.append(paragraph(parts.join(' '), 'explain-sources'));
    }

    if (payload.related?.length) {
        const related = section('Also on this page', 'explain-related');
        payload.related.forEach((item) => {
            const link = document.createElement('button');
            link.type = 'button';
            link.className = 'btn btn-link explain-related-link';
            link.textContent = item.title;
            link.addEventListener('click', () => onRelated(item.key));
            related.append(link);
        });
        frag.append(related);
    }

    return frag;
}

export function createExplain(els, fetchExplanation) {
    const { modal, body, title } = els;
    // Keyed by key plus the parameters it was fetched with, so moving a slider
    // and reopening asks again rather than showing what the last position said.
    const cache = new Map();
    let dialog = null;

    async function load(key, params) {
        const cacheKey = `${key}?${new URLSearchParams(params)}`;

        if (!cache.has(cacheKey)) {
            cache.set(cacheKey, await fetchExplanation(key, params));
        }

        return cache.get(cacheKey);
    }

    async function open(key, params) {
        let payload;

        body.setAttribute('aria-busy', 'true');

        try {
            payload = await load(key, params);
        } catch (err) {
            // Never an empty dialog. A reader who pressed "how is this worked
            // out?" and got a blank box learns nothing and cannot tell whether
            // the app failed or the answer is genuinely nothing.
            body.setAttribute('aria-busy', 'false');
            showToast(err.message || 'Could not work out how to explain that.', { variant: 'danger' });

            return;
        }

        title.textContent = payload.title;
        body.replaceChildren(render(payload, (next) => open(next, params)));
        body.setAttribute('aria-busy', 'false');
        body.scrollTop = 0;

        dialog ??= window.bootstrap.Modal.getOrCreateInstance(modal);
        dialog.show();
    }

    return {
        open,
        // The chart clears its simulation fan whenever a handle moves, and an
        // explanation of that fan is stale for exactly the same reason.
        forget: () => cache.clear(),
    };
}

/** Wired once from app.js; delegated, so markup arriving later still works. */
export function initExplain(fetchExplanation) {
    const modal = document.getElementById('explainModal');

    // The guard is on this module's own element, per the page-module rule. The
    // layout renders it on every authenticated page, so the miss is the guest
    // layout rather than a page that simply has no links.
    if (!modal) return null;

    const explain = createExplain({
        modal,
        body: document.getElementById('explainModalBody'),
        title: document.getElementById('explainModalTitle'),
    }, fetchExplanation);

    // Both listeners share one controller so they can be dropped together.
    // app.js calls this once and never disposes; the disposer exists because
    // these are delegated from `document`, which outlives a jsdom test's DOM —
    // without it every test in explain.test.js would be answered by the
    // listeners of the ones before it.
    const controller = new AbortController();
    const { signal } = controller;

    document.addEventListener('click', (e) => {
        const trigger = e.target.closest('[data-explain]');
        if (!trigger) return;

        e.preventDefault();
        explain.open(trigger.dataset.explain, paramsFor(trigger));
    }, { signal });

    document.addEventListener('retirement:change', () => explain.forget(), { signal });

    return { ...explain, destroy: () => controller.abort() };
}
