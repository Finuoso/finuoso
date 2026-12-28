import Alpine from '@alpinejs/csp';
import * as bootstrap from 'bootstrap';
import { apiFetch } from './api';
// Imported rather than read off `window`: this module is one Vite sees, and the
// window copies exist for the inline page scripts that it does not.
import { applyFormErrors, clearFormErrors } from './modal-form';

/**
 * Repaints the rows a rule write moved.
 *
 * The server decided *which* rows those are and what each now resolves to, by
 * re-running the importer's own tier ladder either side of the write — this
 * only paints the answer, so no precedence is reimplemented here. It is a
 * **diff**, not a list of claims, because an edit can release a row as well as
 * take one, and a released row does not necessarily fall to nothing: a rule the
 * edited one had been shadowing may take it in the same breath, which is why
 * each row names whichever rule holds it now rather than the one just written.
 *
 * The button is re-moded rather than removed. A row a rule holds offers Edit —
 * the rule that decided it is otherwise unidentifiable from the page, since a
 * rule match is deliberately unbadged (see the category rule tier in
 * docs/csv-import-rules.md) — and a row nothing holds goes back to offering Add
 * with the pattern it was rendered with.
 *
 * Exported for its own sake: it needs no layout, so jsdom covers it without any
 * of the stubs the measuring modules need.
 */
/**
 * Set every preview row the classifier tagged with this merchant label to one
 * category, for the "Recognized, but not mapped" card.
 *
 * The sibling of the Alpine component's fanOut(), which keys on a category name
 * the *file* wrote; this keys on a label the classifier answered with. They stay
 * two functions rather than one parameterized helper because a row can carry
 * both — a file whose own category column resolved to nothing and whose payee
 * was also recognized — and whichever card the user touched last should win,
 * which falls out for free when neither knows about the other.
 *
 * Scoped to `tbody` deliberately: the card's own picker also carries
 * data-label, and a fan-out that included it would fight the change event that
 * triggered it. Scoping by where the rows live says that in the selector rather
 * than leaning on the card's `form` attribute, which is there for form
 * association and could reasonably move.
 */
export function fanOutToLabel(root, label, value) {
    if (!label) {
        return 0;
    }

    const rows = [...root.querySelectorAll('tbody select[data-label]')]
        .filter((el) => el.dataset.label === label);

    rows.forEach((el) => { el.value = value; });

    return rows.length;
}

export function applyRuleResult(root, rows) {
    let painted = 0;

    rows.forEach((row) => {
        const select = root.querySelector(`select[name="rows[${row.row}][category_id]"]`);
        if (!select) {
            // An errored row renders no category cell at all, so it has nothing
            // to paint even though a memo rule can still match one.
            return;
        }

        select.value = row.value === null || row.value === undefined ? '' : String(row.value);
        setRuleButtonMode(root.querySelector(`.rule-btn[data-row="${row.row}"]`), row.rule);
        painted += 1;
    });

    return painted;
}

/**
 * What the reader is told a rule write did.
 *
 * It counts **rows the rule holds now**, not rows that just moved: after an
 * edit that narrowed a pattern, "3 rows use it" is the fact being checked, and
 * it is not the size of the diff. Rows an edit let go are worth their own
 * clause, because a pattern trimmed too far is the mistake this dialog exists
 * to let you make and undo — and zero is said out loud rather than left as a
 * message that looks like nothing happened.
 */
export function ruleStatusLine({ editing, using, released = 0 }) {
    const verb = editing ? 'Rule updated' : 'Rule added';
    const rows = (n) => `${n} ${n === 1 ? 'row' : 'rows'}`;

    if (using === 0) {
        return `${verb} — no rows on this page match it${editing ? ' any more' : ''}.`;
    }

    const head = `${verb} — ${rows(using)} on this page ${using === 1 ? 'now uses' : 'now use'} it`;

    return released > 0
        ? `${head}, and ${rows(released)} no longer ${released === 1 ? 'does' : 'do'}.`
        : `${head}.`;
}

/**
 * Flips one button between its two modes in place. Swapping attributes rather
 * than rebuilding the node keeps the Bootstrap modal trigger, the reserved slot
 * width and the row's own identity untouched.
 *
 * Both glyphs are already in the markup and `.is-editing` picks between them —
 * the same "CSS cannot move a DOM node" trick the toolbar and the ledger's bulk
 * columns use. Building an SVG here instead would be a second copy of
 * `x-icon-pencil` free to drift from the component every server-rendered button
 * uses, and a re-moded row would slowly stop matching a reloaded one.
 */
function setRuleButtonMode(button, rule) {
    if (!button) {
        return;
    }

    const payee = button.dataset.payee ?? '';

    if (rule) {
        button.dataset.ruleId = rule.id;
        button.dataset.pattern = rule.pattern;
        button.dataset.match = rule.match_field;
        button.dataset.category = rule.category_id;
        button.title = 'Edit the rule that categorized this';
        button.setAttribute('aria-label', `Edit the rule matching "${rule.pattern}"`);
    } else {
        delete button.dataset.ruleId;
        delete button.dataset.match;
        delete button.dataset.category;
        // Back to the pattern the server derived from this row's own payee,
        // which the button has carried since it was rendered.
        button.dataset.pattern = button.dataset.addPattern ?? payee;
        button.title = 'Always categorize this';
        button.setAttribute('aria-label', `Always categorize ${payee}`);
    }

    button.classList.toggle('is-editing', Boolean(rule));
    button.classList.toggle('btn-outline-secondary', Boolean(rule));
    button.classList.toggle('btn-secondary', !rule);
}

/**
 * How many of the ledger preview's checked rows are dated inside the ledger's
 * starting balance (`data-in-opening`, which the server decides), out of how
 * many are checked. Those rows leave today's balance alone; the rest move it.
 */
export function openingRowCounts(root) {
    const checked = [...root.querySelectorAll('input[type="checkbox"][name^="rows["]:checked')];

    return {
        covered: checked.filter((box) => 'inOpening' in box.dataset).length,
        checked: checked.length,
    };
}

/** The live half of the starting-balance note: which of the checked rows it speaks for. */
export function openingCoverageLine({ covered, checked }) {
    return covered === checked
        ? 'That covers every checked row.'
        : `That covers ${covered} of the ${checked} checked rows; the rest will change the balance.`;
}

// A row's amount comes from either a single signed Amount column or a
// Debit/Credit pair — never both. Picking one style blanks and disables the
// other; blanking must happen before disabling because disabled selects don't
// submit, so a dropped field has to mean the same thing as an empty one.
Alpine.data('importMapping', () => ({
    amount: '',
    debit: '',
    credit: '',
    init() {
        // Read from the root's data attributes rather than taken as arguments:
        // Alpine's CSP build resolves a component *name*, so `importMapping({…})`
        // is not something its evaluator can run. This is safe here because
        // Alpine defers directive handlers and flushes the root's before any
        // child's, so no x-model has bound a select yet.
        const initial = this.$el.dataset;

        this.amount = initial.amount ?? '';
        this.debit = initial.debit ?? '';
        this.credit = initial.credit ?? '';

        // If the header guesses ever set both styles, Amount wins — mirrors
        // CsvImportService::parseAmount() priority.
        if (this.amount !== '') {
            this.debit = '';
            this.credit = '';
        }
    },
    get amountDisabled() {
        return this.debit !== '' || this.credit !== '';
    },
    get splitDisabled() {
        return this.amount !== '';
    },
    pickAmount() {
        if (this.amount !== '') {
            this.debit = '';
            this.credit = '';
        }
    },
}));

/**
 * Put a category created inline into one picker where a reload would render
 * it, under either of the two orders category-options.blade.php draws (the
 * reader's Settings → Appearance choice, carried as `config.sort`).
 *
 * Grouped: optgroups are "<cash-flow heading><separator><group name>", so a
 * new group is slotted by the pair the server sorts on — cash-flow value, then
 * group name — and the option is appended within it, since a new category gets
 * sort_order = max + 1 and is last in its group on the next load too.
 *
 * Alphabetical: optgroups are the heading alone and options are sorted by name,
 * so the option is inserted at its place by name. A name already used in that
 * section is the duplicate case the server marks with the group in
 * parentheses, and every option sharing it — the new one and the ones already
 * there — is relabelled the same way. Options carry data-name/data-group in
 * this mode for exactly that.
 *
 * @param {HTMLSelectElement} select
 * @param {{id: string, name: string, heading: string, group: string}} category
 * @param {{separator: string, headings: Record<string, string>, sort?: string}} config
 */
export function insertCategoryOption(select, category, config) {
    const alphabetical = config.sort === 'alphabetical';
    const label = alphabetical ? category.heading : category.heading + config.separator + category.group;
    const optgroups = [...select.querySelectorAll('optgroup')];

    let group = optgroups.find((g) => g.label === label);
    if (!group) {
        group = document.createElement('optgroup');
        group.label = label;
        // Slot it where a reload would render it, rather than after the last
        // section: a new group is usually not last alphabetically.
        const key = optgroupKey(label, config);
        const after = optgroups.find((g) => {
            const other = optgroupKey(g.label, config);
            return other[0] !== key[0] ? other[0] > key[0] : other[1].localeCompare(key[1]) > 0;
        });
        select.insertBefore(group, after ?? null);
    }

    const option = new Option(category.name, category.id);
    if (!alphabetical) {
        group.appendChild(option);

        return option;
    }

    option.dataset.name = category.name;
    option.dataset.group = category.group;

    const siblings = [...group.querySelectorAll('option')];
    const next = siblings.find((other) => compareNames(other.dataset, category) > 0);
    group.insertBefore(option, next ?? null);

    const key = category.name.toLowerCase();
    const same = [...group.querySelectorAll('option')].filter((o) => (o.dataset.name ?? '').toLowerCase() === key);
    if (same.length > 1) {
        for (const each of same) each.text = `${each.dataset.name} (${each.dataset.group})`;
    }

    return option;
}

// The server's order within a section: strnatcasecmp on the name, then on the
// group. `numeric` is what makes "Item 2" sort before "Item 10" here as it does
// there.
const collator = new Intl.Collator(undefined, { numeric: true, sensitivity: 'base' });

function compareNames(a, b) {
    return collator.compare(a.name ?? '', b.name) || collator.compare(a.group ?? '', b.group);
}

// Split an optgroup label back into the pair the server sorts by: cash-flow
// value, then group name. An alphabetical label is the heading alone, whose
// group reads as ''.
function optgroupKey(label, config) {
    const [heading, group = ''] = label.split(config.separator);
    const flow = Object.keys(config.headings).find((value) => config.headings[value] === heading);

    return [flow === undefined ? Number.MAX_SAFE_INTEGER : Number(flow), group];
}

// Category resolution for both CSV previews: each category <select> carries
// data-cat-key (the normalized name from the file). On the ledger preview the
// distinct-card selects fan their choice out to every per-row select sharing
// the key; the tracking preview has one select per name and so never fans out.
// The inline modal creates a category via the categories JSON endpoint and
// inserts it into every select on the page.
Alpine.data('importCategories', () => ({
    // Read off the root's data-config in init(). Alpine's CSP build evaluates a
    // component *name*, so this cannot be taken as a factory argument the way it
    // was; see the note on the x-data attribute in both preview templates.
    config: {},
    modalKey: null,
    // 'category' (the distinct-name card, the default so the tracking
    // preview's own New… button — which carries no data-cat-kind at all —
    // keeps working unchanged) or 'label' (the merchant-label card).
    modalKind: 'category',
    saving: false,
    error: null,
    // The create-a-rule half. Only the ledger preview renders that modal, so
    // everything below no-ops on the tracking preview, which shares this
    // component and has no payee to write a rule about.
    ruleRow: null,
    rulePayee: '',
    rulePattern: '',
    // The id of the rule being edited, or null when writing a new one. Also
    // what the dialog's own copy keys off — the two modes ask for the same
    // three fields and differ only in what they warn you about.
    editingRule: null,
    savingRule: false,
    ruleStatus: null,
    // The starting-balance note. The tracking preview has no such rows and no
    // note, so both stay zero there.
    openingRows: { covered: 0, checked: 0 },
    init() {
        this.config = JSON.parse(this.$el.dataset.config);
        this.countOpeningRows();

        this.$refs.modal.addEventListener('show.bs.modal', (e) => {
            this.modalKey = e.relatedTarget.dataset.catKey;
            this.modalKind = e.relatedTarget.dataset.catKind ?? 'category';
            this.error = null;
            this.$refs.modalForm.reset();
            // .value assignment bypasses maxlength; server validation caps at 40 too
            this.$refs.modalName.value = e.relatedTarget.dataset.catName.slice(0, 40);
        });

        this.$root.querySelectorAll('[data-bs-toggle="popover"]').forEach((el) => new bootstrap.Popover(el));

        this.$root.querySelector('#importRuleModal')?.addEventListener('show.bs.modal', (e) => {
            const trigger = e.relatedTarget;
            this.ruleRow = trigger.dataset.row;
            this.rulePayee = trigger.dataset.payee;
            this.rulePattern = trigger.dataset.pattern;
            this.editingRule = trigger.dataset.ruleId ?? null;

            if (this.editingRule) {
                // An edit shows the rule as it stands — including a match field
                // and a category that may have nothing to do with this row's
                // payee or its current pick, since one rule serves many rows.
                this.$root.querySelector('#importRuleMatchField').value = trigger.dataset.match;
                this.$root.querySelector('#importRuleCategory').value = trigger.dataset.category;
            } else {
                // The pattern was derived from the payee, so that is the field
                // it is known to match — "either" would also test a memo it was
                // never checked against.
                this.$root.querySelector('#importRuleMatchField').value = 'payee';
                // The category the user just chose on this row is the answer
                // they have already given; asking again would be asking twice.
                const row = this.$root.querySelector(`select[name="rows[${this.ruleRow}][category_id]"]`);
                this.$root.querySelector('#importRuleCategory').value = row?.value ?? '';
            }
            // This form is not a data-modal-form, so modal-form.js's own
            // show.bs.modal listener does not clear its marks — it must.
            clearFormErrors(this.$root.querySelector('#importRuleForm'));
        });
    },
    // Every keyed select that isn't a distinct card's — on the ledger preview
    // that is exactly the per-row selects, on the tracking preview it is the
    // per-name mapping selects.
    rowSelects(key) {
        return [...this.$root.querySelectorAll('select[data-cat-key]:not([data-distinct])')]
            .filter((el) => el.dataset.catKey === key);
    },
    fanOut(event) {
        this.rowSelects(event.target.dataset.catKey)
            .forEach((el) => { el.value = event.target.value; });
    },
    // Alpine's CSP build evaluates a property or method name and nothing else,
    // so each of these stands in for an expression that used to sit in the
    // template. They are not indirection for its own sake — see the CSP entry in
    // the hosting operator's hardening checklist for what the constraint buys.
    get errorClass() {
        return { 'd-none': this.error === null };
    },
    get addingRule() {
        return ! this.editingRule;
    },
    get ruleModalTitle() {
        return this.editingRule ? 'Edit this rule' : 'Always categorize this';
    },
    get saveRuleLabel() {
        return this.savingRule ? 'Saving…' : 'Save rule';
    },
    countOpeningRows() {
        this.openingRows = openingRowCounts(this.$root);
    },
    get coversOpeningRows() {
        return this.openingRows.covered > 0;
    },
    get openingCoverage() {
        return openingCoverageLine(this.openingRows);
    },
    dismissRuleStatus() {
        this.ruleStatus = null;
    },
    fanOutLabel(event) {
        fanOutToLabel(this.$root, event.target.dataset.label, event.target.value);
    },
    async createCategory() {
        this.saving = true;
        this.error = null;
        const body = Object.fromEntries(new FormData(this.$refs.modalForm).entries());
        try {
            const { id } = await apiFetch(this.config.storeUrl, { method: 'POST', body });
            // The rule modal's picker is named explicitly rather than given a
            // data-cat-key: that attribute is what rowSelects() sweeps, and an
            // empty key there would match every row whose file named no category.
            // select[name^="labels["] is the merchant-label card's own pickers.
            // They carry data-label too, but fanOutToLabel() scopes its own sweep
            // to tbody, so naming them explicitly here is the only way a newly
            // created category reaches them.
            this.$root.querySelectorAll('select[data-cat-key], select[name^="labels["], #importRuleCategory').forEach((select) => {
                insertCategoryOption(select, {
                    id: String(id),
                    name: body.name,
                    heading: this.config.headings[body.cash_flow],
                    group: body.group_name,
                }, this.config);
            });

            if (this.modalKind === 'label') {
                const picker = [...this.$root.querySelectorAll('select[data-label]')]
                    .find((el) => el.dataset.label === this.modalKey && el.name === `labels[${this.modalKey}]`);
                if (picker) {
                    picker.value = String(id);
                }
                fanOutToLabel(this.$root, this.modalKey, String(id));
            } else {
                const distinct = [...this.$root.querySelectorAll('select[data-distinct]')]
                    .find((el) => el.dataset.catKey === this.modalKey);
                if (distinct) {
                    distinct.value = String(id);
                }
                this.rowSelects(this.modalKey).forEach((el) => { el.value = String(id); });
            }
            bootstrap.Modal.getInstance(this.$refs.modal).hide();
        } catch (e) {
            this.error = e.message || 'Could not save the category.';
        } finally {
            this.saving = false;
        }
    },
    async saveRule() {
        const form = this.$root.querySelector('#importRuleForm');
        const editing = this.editingRule;
        this.savingRule = true;
        clearFormErrors(form);
        try {
            const { rows, using, released } = await apiFetch(
                editing ? `${this.config.ruleUrl}/${editing}` : this.config.ruleUrl,
                {
                    method: editing ? 'PUT' : 'POST',
                    body: {
                        ...Object.fromEntries(new FormData(form).entries()),
                        token: this.config.token,
                        mapping: this.config.mapping,
                    },
                },
            );
            applyRuleResult(this.$root, rows);
            this.ruleStatus = ruleStatusLine({ editing: Boolean(editing), using, released });
            bootstrap.Modal.getInstance(this.$root.querySelector('#importRuleModal')).hide();
        } catch (e) {
            // An empty `errors` object is still truthy, so the summary line has
            // to be chosen on whether any field was actually named — otherwise
            // a rejection that named none would render nothing at all.
            const errors = e.errors ?? {};
            applyFormErrors(form, errors, Object.keys(errors).length > 0
                ? null
                : (e.message || 'Could not save the rule.'));
        } finally {
            this.savingRule = false;
        }
    },
}));
