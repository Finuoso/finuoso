// The model form: whether anything is pending, and the confirm step for
// "Save these settings".
//
// PENDING STATE
//
// The Overview now holds unsaved work. Both handles move client-side, and the
// guided worksheet stages a dozen rows onto this form rather than saving them,
// so "what is on screen" and "what is stored" can differ by a lot and nothing
// on the page used to say so.
//
// Pending is decided by **the same test RetirementController::modelChanges()
// applies** — third occurrence of one rule, so the button, the confirm modal
// and the write cannot disagree about whether there is anything to do. The
// committed figures are server-rendered onto #modelForm rather than read off
// the handles' opening positions: those agree except when nothing has ever been
// saved for the spend, and that case has to read as pending, because saving
// would write something.
//
// Three consequences, each deliberate:
//
//   - Save and Reset are disabled together. A grayed pair is the page saying
//     "this is what is stored" without a sentence.
//   - The "Not saved yet" tag is shown by the *staged worksheet*, not by the
//     spend differing from what is stored. Dragging a handle plainly moves it;
//     a modal with a submit button in it feels like a save and is not one, and
//     that gap is the only one worth a tag.
//   - Leaving is guarded while there is something to *lose*, which is not the
//     same test. A spend that has never been saved is pending from the moment
//     the page opens, since saving would write the default, but walking away
//     from a default nobody chose loses nothing. So the guard compares the
//     spend with where the handle opened, and Save with what is stored.
//   - beforeunload is armed while that holds, because leaving now discards
//     worksheet rows that used to be written the moment they were entered.
//     Its text is never written, because no browser has honoured a custom
//     beforeunload message in years — they all show their own fixed, generic
//     copy instead (Chrome's "Leave site? Changes you made may not be
//     saved.", Firefox's own similar line). That is unfixable for an actual
//     tab close or refresh. It is fixable for a click on one of this app's
//     own links, which is why #leaveRetirementModal exists: it intercepts
//     those clicks while it holds and says, specifically, what would be lost.
//
// It listens for `retirement:change` and dispatches `retirement:reset` — see
// the event contract at the top of retirement-chart.js.
//
// THE CONFIRM STEP
//
// Fetches a fresh preview of *both* halves on every open of #modelConfirmModal
// (GET /retirement/model/preview) rather than trusting values rendered with the
// page, because both sliders move client-side with no reload — retirement-spend.js's
// own reason for fetching #spendModal's seed on show.bs.modal instead of baking
// it into the page.
//
// An unchanged half is rendered as a muted line rather than hidden: the reader
// is confirming a pair, and being told that the handle they did not move is not
// moving is what makes one button safe to press.
//
// The Confirm button is a plain `form="modelForm"` submit, not an apiFetch call
// — the write itself is still the ordinary redirect/flash POST
// RetirementController::updateModel() already handles, so this module only ever
// reads. It does own one piece of state: Confirm stays disabled until the fetch
// says something would actually change. The Save button outside now guards the
// same thing, so that is a second line rather than the only one — kept, because
// the preview knows things the page cannot (a staged worksheet whose rows sum
// back to the stored figure is still a change), and a modal that opened onto an
// enabled button it should not have is the failure worth keeping cheap.
import { apiFetch } from './api';

const money = new Intl.NumberFormat('en-US', {
    style: 'currency', currency: 'USD', maximumFractionDigits: 2,
});

export function initRetirementModel() {
    const modal = document.getElementById('modelConfirmModal');
    const spendField = document.querySelector('[data-curve-spend]');
    if (!modal || !spendField) return;

    // Absent for a user with no retirement accounts, whose commit is the spend
    // half alone. The server treats the parameter as nullable for the same case.
    const contributionField = document.querySelector('[data-curve-contribution]');

    const loading = modal.querySelector('[data-model-loading]');
    const sections = modal.querySelector('[data-model-sections]');
    const confirm = modal.querySelector('[data-model-confirm]');

    const form = document.getElementById('modelForm');
    const staged = document.querySelector('[data-model-estimate]');

    initPending(form, staged, contributionField, spendField);

    modal.addEventListener('show.bs.modal', async () => {
        loading.textContent = 'Loading…';
        loading.className = 'text-body-secondary mb-0';
        loading.hidden = false;
        sections.hidden = true;
        confirm.disabled = true;

        try {
            const params = new URLSearchParams({ retirement_spend_monthly: spendField.value });
            if (contributionField) params.set('monthly_contribution', contributionField.value);

            // Summarized, not sent: the rows are a POST body's worth of data
            // and the modal needs two facts about them — that they exist, and
            // what rate they carry. The commit gets the rows themselves.
            const worksheet = stagedGrowth(staged);

            if (worksheet !== null) {
                params.set('spend_source', 'worksheet');
                params.set('spend_growth_pct', worksheet);
            }

            const preview = await apiFetch(`/retirement/model/preview?${params}`);
            render(modal, preview, Boolean(contributionField));

            loading.hidden = true;
            sections.hidden = false;
            confirm.disabled = !(preview.contribution.changed || preview.spend.changed);
        } catch (err) {
            loading.textContent = err.message || 'Could not work out what this would change.';
            loading.className = 'text-danger mb-0';
        }
    });
}

/**
 * The inflation rate a staged worksheet is carrying, or null when nothing is
 * staged. Doubles as the "is a worksheet staged?" test, which is why it answers
 * null rather than throwing on an empty container.
 */
function stagedGrowth(staged) {
    return staged?.querySelector('[name="spend_growth_pct"]')?.value ?? null;
}

/**
 * Wire Save, Reset, the unsaved tag and the leave guard to the two handles.
 */
function initPending(form, staged, contributionField, spendField) {
    if (!form) return;

    const save = form.querySelector('[data-model-save]');
    const reset = form.querySelector('[data-model-reset]');
    const tag = document.querySelector('[data-model-estimate-tag]');

    const committedContribution = Number(form.dataset.modelCommittedContribution ?? 0) || 0;

    // Empty means null, which is not zero: nothing has ever been saved for the
    // spend, and anything at all is then a change — including the figure
    // RetirementAxis put on the handle by default, which is why the page opens
    // pending in that case. Number('') is 0, so the string has to be tested
    // before it is converted. `spendBaseline` is mutable rather than a `const`
    // alongside `committedContribution`: once Reset actually runs, the handle
    // is back at that same default and a save from here would write nothing
    // new, so the baseline is promoted to it — otherwise a null baseline never
    // stops meaning "changed" and Reset could never settle the pair, however
    // many times it was pressed.
    let spendBaseline = (form.dataset.modelCommittedSpend ?? '') === ''
        ? null
        : Number(form.dataset.modelCommittedSpend);

    // Where the handle opened. Differs from the stored figure only when there
    // is none, which is the case the leave guard has to let through.
    const openedSpend = Number(spendField.value) || 0;

    let unsaved = false;
    let reasons = { worksheet: false, spend: false, contribution: false };

    const evaluate = () => {
        const hasWorksheet = stagedGrowth(staged) !== null;
        const spend = Number(spendField.value) || 0;

        // Deliberately the same three tests RetirementController::modelChanges()
        // makes, at the two decimal places both figures are stored to.
        const spendMoved = hasWorksheet
            || spendBaseline === null
            || Math.abs(spend - spendBaseline) >= 0.005;

        const contributionMoved = contributionField !== null
            && Math.abs((Number(contributionField.value) || 0) - committedContribution) >= 0.005;

        const pending = spendMoved || contributionMoved;
        const spendTouched = hasWorksheet
            || Math.abs(spend - (spendBaseline ?? openedSpend)) >= 0.005;

        unsaved = spendTouched || contributionMoved;
        reasons = { worksheet: hasWorksheet, spend: spendTouched, contribution: contributionMoved };

        if (save) save.disabled = !pending;
        if (reset) reset.disabled = !pending;
        if (tag) tag.hidden = !hasWorksheet;
    };

    document.addEventListener('retirement:change', evaluate);

    reset?.addEventListener('click', () => {
        // The rows go first: the chart answers `retirement:reset` by applying,
        // which dispatches `retirement:change` straight back into evaluate(),
        // and that has to see an empty container.
        staged?.replaceChildren();
        document.dispatchEvent(new CustomEvent('retirement:reset'));
        // Read after the dispatch, once the chart has applied: this is exactly
        // the figure `curve.spend.selected` put on the handle, i.e. the one a
        // Save would still write. Harmless to repeat when a spend was already
        // committed — RetirementAxis renders that same figure as an exact grid
        // sample, so this is a no-op there.
        spendBaseline = Number(spendField.value) || 0;
        evaluate();
    });

    // The page holds worksheet rows that used to be written the moment they
    // were typed. Nothing else on this form is recoverable either — both
    // handles go back to the stored figures on the next load.
    window.addEventListener('beforeunload', (event) => {
        if (!unsaved) return;
        event.preventDefault();
        // Assigning returnValue is what still arms the prompt in Safari and
        // older Chromium; the text itself has been ignored by every browser
        // for years, so there is no copy to write here.
        event.returnValue = '';
    });

    // Saving *is* leaving, so the guard has to stand down before the navigation
    // it would otherwise interrupt. submit fires on the confirm modal's button,
    // which is a plain form="modelForm" submit.
    form.addEventListener('submit', () => { unsaved = false; });

    initLeaveGuard(() => unsaved, () => reasons, () => { unsaved = false; });

    evaluate();
}

/**
 * The one thing beforeunload cannot say: a click on one of this app's own
 * links stays inside the app, so it can be intercepted and told what would
 * actually be lost, rather than falling through to the browser's generic
 * "may not be saved" prompt. Delegated from `document`, like the other
 * page-wide listeners in this file, and active only while something would be lost.
 */
// One page ever calls initRetirementModel(), so this only matters for tests
// re-mounting the page inside one module instance: without it, each mount's
// document-level click listener would outlive the mount that added it and
// keep answering for buttons and closures a later test replaced.
let teardownLeaveGuard = null;

function initLeaveGuard(isUnsaved, currentReasons, clearUnsaved) {
    const modal = document.getElementById('leaveRetirementModal');
    teardownLeaveGuard?.();
    teardownLeaveGuard = null;
    if (!modal) return;

    const message = modal.querySelector('[data-leave-message]');
    const confirmLeave = modal.querySelector('[data-leave-confirm]');
    let pendingHref = null;

    const onClick = (event) => {
        if (!isUnsaved()) return;
        if (event.defaultPrevented || event.button !== 0) return;
        if (event.metaKey || event.ctrlKey || event.shiftKey || event.altKey) return;

        const link = event.target.closest('a[href]');
        if (!link || link.target === '_blank' || link.hasAttribute('download')) return;

        const href = link.getAttribute('href');
        if (!href || href.startsWith('#') || /^(mailto|tel):/.test(href)) return;

        event.preventDefault();
        pendingHref = link.href;
        message.textContent = leaveMessageText(currentReasons());
        window.bootstrap.Modal.getOrCreateInstance(modal).show();
    };

    const onConfirm = () => {
        // Standing down here, the same as on submit, is what stops the native
        // beforeunload prompt from also firing on the navigation this button
        // is about to cause.
        clearUnsaved();
        window.bootstrap.Modal.getOrCreateInstance(modal).hide();
        if (pendingHref) window.location.href = pendingHref;
    };

    document.addEventListener('click', onClick);
    confirmLeave?.addEventListener('click', onConfirm);

    teardownLeaveGuard = () => {
        document.removeEventListener('click', onClick);
        confirmLeave?.removeEventListener('click', onConfirm);
    };
}

/** What leaving right now would actually discard. */
function leaveMessageText({ worksheet, spend, contribution }) {
    const parts = [];
    if (worksheet) parts.push('a staged spend worksheet');
    if (contribution) parts.push('a moved contribution amount');
    if (spend && !worksheet) parts.push('a moved spend amount');

    if (!parts.length) return 'You have unsaved changes on this page. Leaving now will discard them.';

    const what = parts.length === 1
        ? parts[0]
        : `${parts.slice(0, -1).join(', ')}${parts.length > 2 ? ',' : ''} and ${parts[parts.length - 1]}`;

    return `You have ${what} that ${parts.length === 1 ? "hasn't" : "haven't"} been saved. `
        + `Leaving now will discard ${parts.length === 1 ? 'it' : 'them'}.`;
}

function render(modal, preview, hasAccounts) {
    const summary = modal.querySelector('[data-model-contribution-summary]');
    const rows = modal.querySelector('[data-model-contribution-rows]');
    const spend = modal.querySelector('[data-model-spend-summary]');
    const note = modal.querySelector('[data-model-spend-note]');

    if (!hasAccounts) {
        summary.className = 'mb-2 text-body-secondary';
        summary.textContent = 'You have no retirement accounts yet, so there is nothing to contribute to.';
        rows.replaceChildren();
    } else if (preview.contribution.changed) {
        summary.className = 'mb-2';
        summary.replaceChildren(
            change(preview.contribution.from, preview.contribution.to),
            ' a month, split across your accounts as they are weighted now:',
        );
        rows.replaceChildren(...preview.contribution.rows.map(accountRow));
    } else {
        summary.className = 'mb-2 text-body-secondary';
        summary.textContent = `Unchanged at ${money.format(preview.contribution.from)} a month.`;
        rows.replaceChildren();
    }

    if (preview.spend.changed) {
        spend.className = 'mb-0';
        // A null `from` is "nothing saved yet", which is a different statement
        // from $0 a month and must not render as one.
        spend.replaceChildren(
            preview.spend.from === null
                ? strong(`${money.format(preview.spend.to)} a month`)
                : change(preview.spend.from, preview.spend.to),
            preview.spend.from === null
                ? " in today's money, where nothing was saved before."
                : " a month, in today's money.",
            ...worksheetNote(preview.spend),
        );
    } else {
        spend.className = 'mb-0 text-body-secondary';
        spend.textContent = `Unchanged at ${money.format(preview.spend.from)} a month in today's money.`;
    }

    note.hidden = !preview.spend.clears_derivation;
    note.textContent = preview.spend.clears_derivation
        ? `This replaces the figure you worked out from ${preview.spend.source_year ?? 'your spending'},`
            + ' and that working is not kept.'
        : '';
}

/**
 * What a staged worksheet adds to the spend line.
 *
 * The rate is here rather than in a section of its own because it is the one
 * thing the worksheet changes that neither handle shows — and because the chart
 * behind the modal is still drawn at the *old* rate: growth lives inside the
 * basis coefficients, so the browser cannot recompose for it and the redirect
 * after saving is what puts the curve right. Saying so is the mitigation.
 */
function worksheetNote(spend) {
    if (!spend.from_worksheet) return [];

    const where = spend.source_year ? ` your ${spend.source_year} spending` : ' your spending';
    const parts = [` Worked out from${where}.`];

    if (spend.growth?.changed) {
        parts.push(` Inflation ${percent(spend.growth.from)} → `, strong(percent(spend.growth.to)), '.');
    }

    return parts;
}

function percent(value) {
    return `${Number(value).toFixed(2).replace(/\.?0+$/, '')}%`;
}

function accountRow(row) {
    const li = document.createElement('li');
    li.append(`${row.name}: `, change(row.current, row.target));
    return li;
}

function change(from, to) {
    const wrap = document.createElement('span');
    const before = document.createElement('span');
    before.className = 'text-body-secondary';
    before.textContent = money.format(from);
    wrap.append(before, ' → ', strong(money.format(to)));
    return wrap;
}

function strong(text) {
    const el = document.createElement('strong');
    el.textContent = text;
    return el;
}
