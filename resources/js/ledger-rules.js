// Payee rules written from the ledger (the ledger-rule rule in
// docs/csv-import-rules.md): from one row, in the edit dialog's rule section,
// and from a selection, as the bulk Categorize dialog's "From now on" tick.
//
// Both share the fields in ledger/partials/_rule-fields.blade.php and one
// behaviour, mountRuleFields(): as the reader types a pattern, ask the server
// what it would claim in this ledger (GET rules/reach) and say so under the
// field. Neither dialog saves a rule here. The edit dialog's fields post with
// its own form, and the bulk dialog hands payload() to ledger-bulk.js, which
// sends it with the batch.
//
// The sentences are exported so vitest can pin them; the server sends counts,
// never copy.

/** How long typing pauses before the reach is asked for. */
const WAIT = 300;

const plural = (count, one, many = `${one}s`) => (count === 1 ? one : many);

/**
 * What the pattern would claim, in one or two sentences.
 *
 * "Matches 14 transactions in this account: 9 already under Fuel,
 * 3 uncategorized, 2 under Pharmacy (e.g. WALGREENS #1234). Rules never move a
 * transaction you have already filed."
 *
 * @param {object} reach  LedgerRuleService::reach()'s answer
 * @param {string} categoryName  what the rule would file into, or '' when none is chosen
 */
export function reachLine(reach, categoryName = '') {
    if (!reach) return '';
    if (reach.duplicate) {
        const into = reach.duplicate.category ? ` (into ${reach.duplicate.category})` : '';
        return `You already have a rule for “${reach.duplicate.pattern}”${into}. Edit that one instead.`;
    }

    const lead = reach.matches_row === false ? 'It does not match this transaction. ' : '';
    if (reach.matches === 0) {
        return `${lead}Nothing in this account matches it yet.`;
    }

    const parts = [];
    if (reach.filed > 0) {
        parts.push(categoryName ? `${reach.filed} already under ${categoryName}` : `${reach.filed} already filed`);
    }
    const waiting = reach.waiting?.length ?? 0;
    if (waiting > 0) parts.push(`${waiting} uncategorized`);
    for (const other of reach.elsewhere ?? []) {
        parts.push(`${other.count} under ${other.category} (e.g. ${other.example})`);
    }
    const named = (reach.elsewhere ?? []).reduce((sum, other) => sum + other.count, 0);
    if (reach.elsewhere_total > named) parts.push(`${reach.elsewhere_total - named} under other categories`);
    if (reach.outranked > 0 && reach.outranked_by) {
        parts.push(`${reach.outranked} filed first by your rule “${reach.outranked_by.pattern}”`);
    }

    const noun = plural(reach.matches, 'transaction');
    let line = `${lead}Matches ${reach.matches} ${noun} in this account`;
    line += parts.length ? `: ${parts.join(', ')}.` : '.';
    if (reach.elsewhere_total > 0) line += ' Rules never move a transaction you have already filed.';
    if (reach.released > 0) {
        line += ` ${reach.released} it matched before no longer ${plural(reach.released, 'matches', 'match')}, and keep their category.`;
    }

    return line;
}

/** The "file the waiting ones too" checkbox's label. */
export function waitingLabel(count) {
    return count === 1
        ? 'Also file the uncategorized transaction it matches here now'
        : `Also file the ${count} uncategorized transactions it matches here now`;
}

/**
 * The edit dialog's line about the category a rule files into. A rule takes
 * the dialog's picker, so an edit that changes the picker moves the rule too,
 * and that must be said rather than discovered.
 */
export function introLine({ editing, target, was = '' }) {
    if (!target) return 'Choose a category above for the rule to file into.';
    if (!editing) {
        return `Files new transactions into ${target} as they are imported or synced. It never moves one you have already filed.`;
    }
    const lead = was && was !== target ? `Will file into ${target} instead of ${was}.` : `Files into ${target}.`;

    return `${lead} A change applies to new transactions; ones it already filed keep their category.`;
}

/** The line naming the rule that already matches a row (the "a rule holds it" mode). */
export function holderLine({ pattern, category, filesHere }) {
    const into = category ? ` under ${category}` : '';
    return filesHere
        ? `Your rule “${pattern}” files this payee${into}.`
        : `Your rule “${pattern}” would file this payee${into}.`;
}

/**
 * One set of rule fields and its live reach line.
 *
 * @param {HTMLElement} container  holds a [data-rule-fields] block
 * @param {object} opts
 * @param {(url: string, opts?: object) => Promise<any>} opts.request
 * @param {() => object} opts.params  the rest of the reach query: category_id, rule_id, row, exclude
 * @param {() => string} opts.categoryName
 * @param {number} [opts.wait]
 */
export function mountRuleFields(container, { request, params, categoryName, wait = WAIT }) {
    const root = container.matches?.('[data-rule-fields]') ? container : container.querySelector('[data-rule-fields]');
    const pattern = root.querySelector('[data-rule-pattern]');
    const field = root.querySelector('[data-rule-match-field]');
    const reachEl = root.querySelector('[data-rule-reach]');
    const waitingWrap = root.querySelector('[data-rule-waiting]');
    const waitingBox = root.querySelector('[data-rule-file-waiting]');
    const waitingLabelEl = root.querySelector('[data-rule-waiting-label]');
    const url = root.dataset.reachUrl;

    let timer = null;
    // Every ask is numbered and only the newest may paint, so a slow answer
    // for "SHE" never lands over the one for "SHELL OIL".
    let seq = 0;

    function showWaiting(count) {
        waitingWrap.classList.toggle('d-none', count === 0);
        if (count > 0) waitingLabelEl.textContent = waitingLabel(count);
    }

    function query(text) {
        const search = new URLSearchParams({ pattern: text, match_field: field.value });
        for (const [key, value] of Object.entries(params())) {
            if (value === null || value === undefined || value === '') continue;
            if (Array.isArray(value)) value.forEach((each) => search.append(`${key}[]`, each));
            else search.set(key, value);
        }

        return `${url}?${search}`;
    }

    async function refresh() {
        clearTimeout(timer);
        const mine = ++seq;
        const text = pattern.value.trim();
        if (text === '') {
            reachEl.textContent = '';
            showWaiting(0);
            return;
        }
        try {
            const reach = await request(query(text));
            if (mine !== seq) return;
            reachEl.textContent = reachLine(reach, categoryName());
            showWaiting(reach?.duplicate ? 0 : (reach?.waiting?.length ?? 0));
        } catch {
            if (mine !== seq) return;
            // A refused ask (a half-typed pattern past the column, demo mode)
            // says nothing rather than something wrong. Save still validates.
            reachEl.textContent = '';
            showWaiting(0);
        }
    }

    pattern.addEventListener('input', () => {
        clearTimeout(timer);
        timer = setTimeout(refresh, wait);
    });
    field.addEventListener('change', refresh);

    return {
        set(text, matchField = 'payee') {
            pattern.value = text ?? '';
            field.value = matchField || 'payee';
            waitingBox.checked = true;
            reachEl.textContent = '';
            showWaiting(0);
        },
        refresh,
        cancel() {
            clearTimeout(timer);
            seq++;
        },
        focus() {
            pattern.focus();
        },
        values() {
            return {
                pattern: pattern.value.trim(),
                match_field: field.value,
                file_waiting: !waitingWrap.classList.contains('d-none') && waitingBox.checked,
            };
        },
    };
}

function selectedName(picker) {
    if (!picker || picker.value === '') return '';
    return picker.selectedOptions?.[0]?.textContent.trim() ?? '';
}

/**
 * The edit dialog's rule section. Shown for an edited row that a rule could
 * file: not a new transaction, not a transfer leg, not in split mode.
 *
 * @param {Document|HTMLElement} root
 * @param {(url: string, opts?: object) => Promise<any>} request
 */
export function initTransactionRule(root = document, request = (...args) => window.apiFetch(...args), wait = WAIT) {
    const modal = root.querySelector('#transactionModal');
    const section = modal?.querySelector('#txnRuleField');
    if (!section) return null;

    const picker = modal.querySelector('#txnCategory');
    const pickerField = modal.querySelector('#txnCategoryField');
    const holder = section.querySelector('[data-rule-holder]');
    const holderText = section.querySelector('[data-rule-holder-text]');
    const editBtn = section.querySelector('[data-rule-edit]');
    const addBtn = section.querySelector('[data-rule-add]');
    const editor = section.querySelector('[data-rule-editor]');
    const openInput = section.querySelector('[data-rule-open]');
    const idInput = section.querySelector('[data-rule-id]');
    const title = section.querySelector('[data-rule-editor-title]');
    const intro = section.querySelector('[data-rule-intro]');

    /** The row's Edit button, whose dataset is everything known about the row. */
    let trigger = null;

    const fields = mountRuleFields(editor, {
        request,
        wait,
        params: () => ({
            category_id: picker?.value ?? '',
            rule_id: idInput.value,
            row: trigger?.dataset.id ?? '',
            exclude: trigger?.dataset.id ? [trigger.dataset.id] : [],
        }),
        categoryName: () => selectedName(picker),
    });

    const isOpen = () => openInput.value === '1';
    const editing = () => isOpen() && idInput.value !== '';

    function eligible() {
        const data = trigger?.dataset ?? {};
        return data.mode === 'edit' && data.transfer !== '1' && !pickerField?.classList.contains('d-none');
    }

    function render() {
        const show = eligible();
        section.classList.toggle('d-none', !show);
        if (!show) {
            if (isOpen()) collapse();
            return;
        }

        const data = trigger.dataset;
        const held = Boolean(data.ruleId);
        holder.classList.toggle('d-none', !held);
        if (held) {
            holderText.textContent = holderLine({
                pattern: data.rulePattern,
                category: data.ruleCategoryName,
                filesHere: (data.category ?? '') === (data.ruleCategory ?? ''),
            });
        }
        editBtn.classList.toggle('d-none', isOpen());
        addBtn.classList.toggle('d-none', held || isOpen());
        renderIntro();
    }

    function renderIntro() {
        if (!isOpen()) return;
        intro.textContent = introLine({
            editing: editing(),
            target: selectedName(picker),
            was: editing() ? (trigger?.dataset.ruleCategoryName ?? '') : '',
        });
    }

    function open(asEdit) {
        const data = trigger.dataset;
        openInput.value = '1';
        idInput.value = asEdit ? data.ruleId : '';
        title.textContent = asEdit ? `Edit rule “${data.rulePattern}”` : 'New payee rule';
        editor.classList.remove('d-none');
        // A rule files into the picker's category. Editing one from a row that
        // has none yet would otherwise start from "— Uncategorized —", where Save
        // is refused, so start where the rule already files, which is also where
        // the rule is about to put this row.
        if (asEdit && picker && picker.value === '' && data.ruleCategory) picker.value = data.ruleCategory;
        fields.set(asEdit ? data.rulePattern : (data.ruleProposal || data.payee || ''), asEdit ? data.ruleField : 'payee');
        render();
        fields.refresh();
        fields.focus();
    }

    function collapse() {
        openInput.value = '0';
        idInput.value = '';
        editor.classList.add('d-none');
        fields.cancel();
    }

    addBtn.addEventListener('click', () => open(false));
    editBtn.addEventListener('click', () => open(true));
    section.querySelector('[data-rule-cancel]')?.addEventListener('click', () => {
        collapse();
        render();
        (editBtn.classList.contains('d-none') ? addBtn : editBtn).focus();
    });

    picker?.addEventListener('change', () => {
        if (!isOpen()) return;
        renderIntro();
        fields.refresh();
    });

    modal.addEventListener('show.bs.modal', (e) => {
        trigger = e.relatedTarget ?? null;
        collapse();
        render();
    });
    modal.addEventListener('hidden.bs.modal', (e) => {
        if (e.target === modal) collapse();
    });

    // ledger-splits.js swaps the Category slot for the split editor by hiding
    // the picker's wrapper; a rule files nothing in split mode, so follow it.
    if (pickerField && typeof MutationObserver !== 'undefined') {
        new MutationObserver(render).observe(pickerField, { attributes: true, attributeFilter: ['class'] });
    }

    return { render, open, collapse, trigger: () => trigger };
}

/**
 * The bulk Categorize dialog's "From now on" tick. ledger-bulk.js owns the
 * selection, so it calls open() with the selection body as the dialog opens and
 * payload() as it sends.
 *
 * @param {Document|HTMLElement} root
 * @param {(url: string, opts?: object) => Promise<any>} request
 */
export function initBulkRuleOffer(root = document, request = (...args) => window.apiFetch(...args), wait = WAIT) {
    const modal = root.querySelector('#bulkCategoryModal');
    const block = modal?.querySelector('[data-bulk-rule]');
    if (!block) return null;

    const none = modal.querySelector('[data-bulk-rule-none]');
    const box = block.querySelector('[data-bulk-rule-on]');
    const body = block.querySelector('[data-bulk-rule-body]');
    const picker = modal.querySelector('#bulkCategory');

    let exclude = [];
    let seq = 0;

    const fields = mountRuleFields(body, {
        request,
        wait,
        params: () => ({ category_id: picker?.value ?? '', exclude }),
        categoryName: () => selectedName(picker),
    });

    box.addEventListener('change', () => {
        body.classList.toggle('d-none', !box.checked);
        if (box.checked) fields.refresh();
    });
    picker?.addEventListener('change', () => {
        if (box.checked) fields.refresh();
    });

    async function open(selection) {
        const mine = ++seq;
        block.classList.add('d-none');
        none?.classList.add('d-none');
        box.checked = false;
        body.classList.add('d-none');
        fields.cancel();
        exclude = selection?.ids ?? [];

        try {
            const derived = await request(block.dataset.deriveUrl, { method: 'POST', body: selection });
            if (mine !== seq) return;
            if (derived?.pattern) {
                fields.set(derived.pattern, 'payee');
                block.classList.remove('d-none');
            } else if (none && derived && (derived.payees === null || derived.payees > 1)) {
                none.textContent = derived.payees === null
                    ? 'Too many different payees here to make one rule from.'
                    : 'These payees share no text to make a rule from.';
                none.classList.remove('d-none');
            }
        } catch {
            // The offer is an extra: the batch works without it.
        }
    }

    function payload() {
        if (block.classList.contains('d-none') || !box.checked) return null;
        return fields.values();
    }

    return { open, payload };
}
