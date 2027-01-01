/**
 * The debt advisor's three tabs.
 *
 * This was an inline `@push('scripts')` block on the one page the advisor used
 * to be. Splitting the page into tabs and giving plans their own modals put it
 * well past what belongs inline, so it moved here and is wired once from
 * app.js — the same trip the tracking and insurance scripts have made.
 *
 * Everything is delegated from `document` and guarded on the element existing,
 * so one module serves all three tabs and none of them has to know which of
 * these controls it happens to render.
 */

import { apiFetch } from './api';
import { createChargeForecast } from './charge-forecast';

/** Show the fieldset for the selected action kind and disable the rest. */
function syncActionFields(form) {
    const type = form.querySelector('#actionType');
    if (!type) return;

    form.querySelectorAll('[data-action-fields]').forEach((set) => {
        const on = set.dataset.actionFields === type.value;
        set.classList.toggle('d-none', !on);
        // Disabled, not merely hidden: a disabled input is not submitted, so
        // the posted params are exactly one action's shape — and a `required`
        // control that is hidden but enabled makes the form permanently
        // un-submittable with nothing on screen to explain why.
        set.disabled = !on;
    });

    const help = form.querySelector('#actionTypeHelp');
    if (help) {
        help.textContent = type.selectedOptions[0]?.dataset.description ?? '';
    }
}

/**
 * Lock Current balance to the linked account's own figure, the savings-goal
 * modal's account-link pattern narrowed to one account. `readOnly`, not
 * `disabled` — the insurance needs modal's reasoning for its own linked
 * amount field applies here too: a disabled field posts nothing, and this one
 * is `required`, so a linked-but-disabled save would 422 on its own locked
 * field. The server re-derives the figure from the account regardless; this
 * is display, not the trust boundary.
 */
function syncDebtBalanceField() {
    const accountSelect = document.getElementById('debtAccount');
    const balance = document.getElementById('debtBalance');
    const hint = document.getElementById('debtBalanceHint');
    if (!accountSelect || !balance) return;

    const option = accountSelect.selectedOptions[0];
    const linked = accountSelect.value !== '';

    balance.readOnly = linked;
    balance.classList.toggle('derived', linked);
    hint?.classList.toggle('d-none', !linked);
    if (linked) balance.value = Number(option.dataset.balance).toFixed(2);
}

/**
 * The charge block's elements, gathered once. A flat map rather than the module
 * reaching for ids itself, so charge-forecast.test.js can hand it a fixture and
 * the module never touches `document`.
 */
function chargeElements(accountSelect) {
    const el = (id) => document.getElementById(id);

    return {
        account: accountSelect,
        section: el('chargeSection'),
        fields: el('chargeFields'),
        add: el('chargeAdd'),
        clear: el('chargeClear'),
        loading: el('chargeLoading'),
        strip: el('chargeStrip'),
        range: el('chargeRange'),
        claims: el('chargeClaims'),
        claimBlurb: el('chargeClaimBlurb'),
        dial: el('chargeDial'),
        same: el('chargeSame'),
        reduced: el('chargeReduced'),
        frozen: el('chargeFrozen'),
        pctInput: el('chargePct'),
        result: el('chargeResult'),
        manualToggle: el('chargeManualToggle'),
        manual: el('chargeManual'),
        manualInput: el('chargeManualInput'),
        categories: el('chargeCategories'),
        caveat: el('chargeCaveat'),
        basis: el('chargeBasis'),
        pctField: el('chargePctField'),
        stat: el('chargeStat'),
    };
}

function initDebtModal() {
    const modal = document.getElementById('debtModal');
    if (!modal) return;

    const accountSelect = document.getElementById('debtAccount');

    // The ongoing-charges block is only wired when its markup is present —
    // it renders on the Debts tab only, and only when the user has accounts.
    const charge = document.getElementById('chargeSection')
        ? createChargeForecast(chargeElements(accountSelect), (accountId) =>
            apiFetch(`/debts/charge-observation/${accountId}`))
        : null;

    accountSelect?.addEventListener('change', () => {
        syncDebtBalanceField();
        charge?.accountChanged();
        suggestRegularOnly();
    });

    // A new debt linked to a loan account starts kept to its regular payment.
    // Only until the reader touches the box, and never on a debt they already have.
    const regularOnly = document.getElementById('debtRegularOnly');
    let suggestRegular = false;
    const suggestRegularOnly = () => {
        if (suggestRegular) regularOnly.checked = accountSelect?.selectedOptions[0]?.dataset.loan !== undefined;
    };
    regularOnly.addEventListener('change', () => { suggestRegular = false; });

    const promoFields = document.getElementById('promoFields');
    const promoAdd = document.getElementById('promoAdd');
    const promoApr = document.getElementById('debtPromoApr');
    const promoEnds = document.getElementById('debtPromoEnds');
    const promoNote = document.getElementById('promoExpiredNote');

    const setPromoVisible = (show) => {
        promoFields.classList.toggle('d-none', !show);
        promoAdd.classList.toggle('d-none', show);
    };

    const updatePromoNote = () => {
        const today = new Date().toLocaleDateString('en-CA'); // YYYY-MM-DD, local time
        promoNote.classList.toggle('d-none', !(promoEnds.value && promoEnds.value < today));
    };

    const debtForm = document.getElementById('debtForm');
    const assetFields = document.getElementById('assetFields');
    const assetAdd = document.getElementById('assetAdd');
    const assetSelect = document.getElementById('debtAsset');

    const setAssetVisible = (show) => {
        assetFields.classList.toggle('d-none', !show);
        assetAdd.classList.toggle('d-none', show);
    };
    const resetAsset = (value) => {
        assetSelect.value = value;
        document.getElementById('debtAssetName').value = '';
        document.getElementById('debtAssetValue').value = '';
        syncAssetPicker(debtForm);
        setAssetVisible(value !== '');
    };

    assetAdd.addEventListener('click', () => {
        setAssetVisible(true);
        assetSelect.focus();
    });
    document.getElementById('assetClear').addEventListener('click', () => resetAsset(''));
    assetSelect.addEventListener('change', () => syncAssetPicker(debtForm));

    const constraintFields = document.getElementById('constraintFields');
    const constraintAdd = document.getElementById('constraintAdd');
    const constraintTarget = document.getElementById('debtBalanceTarget');
    const constraintPayBy = document.getElementById('debtPayBy');
    const constraintNotice = document.getElementById('constraintNotice');
    const constraintCaveat = document.getElementById('constraintCaveat');

    const setConstraintVisible = (show) => {
        constraintFields.classList.toggle('d-none', !show);
        constraintAdd.classList.toggle('d-none', show);
    };

    // The sentence is fetched rather than computed here on purpose: the figure
    // it quotes is the calculator's own max(minimum, required) across a promo
    // rate step, and a second implementation of that in JS is how two surfaces
    // start quoting different numbers for the same debt.
    let noticeTimer;
    let noticeSeq = 0;

    const refreshNotice = () => {
        clearTimeout(noticeTimer);
        noticeTimer = setTimeout(async () => {
            if (constraintFields.classList.contains('d-none')) return;

            const balance = document.getElementById('debtBalance').value;
            if (!balance) return;

            const seq = ++noticeSeq;
            try {
                const data = await apiFetch('/debts/requirement', {
                    method: 'POST',
                    body: {
                        balance,
                        apr_pct: document.getElementById('debtApr').value || 0,
                        promo_apr_pct: promoApr.value || null,
                        promo_ends_on: promoEnds.value || null,
                        deferred_interest: document.getElementById('debtDeferred').checked,
                        minimum_payment: document.getElementById('debtMinimum').value || 0,
                        balance_target: constraintTarget.value || null,
                        pay_by_date: constraintPayBy.value || null,
                    },
                });
                // A slower earlier request must not overwrite a newer answer.
                if (seq !== noticeSeq) return;

                constraintNotice.textContent = data.notice.text;
                constraintCaveat.textContent = data.notice.caveat ?? '';
                constraintCaveat.classList.toggle('d-none', !data.notice.caveat);
            } catch {
                // Advisory only — the fields still save, so a failed preview
                // says nothing rather than blocking the form.
                constraintNotice.textContent = '';
                constraintCaveat.classList.add('d-none');
            }
        }, 350);
    };

    constraintAdd.addEventListener('click', () => {
        setConstraintVisible(true);
        constraintTarget.focus();
        refreshNotice();
    });
    document.getElementById('constraintClear').addEventListener('click', () => {
        constraintTarget.value = '';
        constraintPayBy.value = '';
        setConstraintVisible(false);
    });
    [constraintTarget, constraintPayBy].forEach((el) => {
        el.addEventListener('input', refreshNotice);
        el.addEventListener('change', refreshNotice);
    });
    // The sentence also moves when the figures it is derived from move.
    ['debtBalance', 'debtApr', 'debtMinimum'].forEach((id) => {
        document.getElementById(id).addEventListener('input', refreshNotice);
    });

    promoAdd.addEventListener('click', () => {
        setPromoVisible(true);
        promoApr.focus();
    });
    promoEnds.addEventListener('change', () => {
        updatePromoNote();
        refreshNotice();
    });
    // A promotional rate lowers what a pay-by date demands, so the constraint
    // sentence moves with it — this is the same coupling promoPayByRelief()
    // reports on the Overview.
    promoApr.addEventListener('input', refreshNotice);
    document.getElementById('promoClear').addEventListener('click', () => {
        promoApr.value = '';
        promoEnds.value = '';
        document.getElementById('debtDeferred').checked = false;
        setPromoVisible(false);
        updatePromoNote();
        refreshNotice();
    });

    modal.addEventListener('show.bs.modal', (e) => {
        const t = e.relatedTarget;
        const edit = t.dataset.mode === 'edit';
        const set = (id, value) => {
            document.getElementById(id).value = value;
        };

        document.getElementById('debtModalTitle').textContent = edit ? 'Edit Debt' : 'Add Debt';
        set('debtMethod', edit ? 'PUT' : 'POST');
        document.getElementById('debtForm').action = edit ? `/debts/${t.dataset.id}` : '/debts';
        set('debtName', edit ? t.dataset.name : '');
        set('debtCategory', edit ? t.dataset.category || '' : '');
        resetAsset(edit ? t.dataset.asset || '' : '');
        if (accountSelect) {
            // An account already linked to a *different* debt is not offered —
            // account_id is unique, and two debts pointing at one card would
            // double-count a single real balance. This debt's own current link
            // stays selectable on its own row.
            accountSelect.querySelectorAll('option[data-linked-debt]').forEach((option) => {
                option.hidden = option.dataset.linkedDebt !== (edit ? t.dataset.id : '');
            });
            accountSelect.value = edit ? t.dataset.account || '' : '';
        }
        set('debtBalance', edit ? t.dataset.balance : '');
        syncDebtBalanceField();
        set('debtApr', edit ? t.dataset.apr : '');
        set('debtMinimum', edit ? t.dataset.minimum : '');
        regularOnly.checked = edit && t.dataset.regularOnly === '1';
        suggestRegular = !edit;
        promoApr.value = edit ? t.dataset.promoApr || '' : '';
        promoEnds.value = edit ? t.dataset.promoEnds || '' : '';
        document.getElementById('debtDeferred').checked = edit && t.dataset.deferred === '1';
        set('debtBalanceTarget', edit ? t.dataset.balanceTarget || '' : '');
        set('debtPayBy', edit ? t.dataset.payBy || '' : '');
        setPromoVisible(promoApr.value !== '' || promoEnds.value !== '');
        updatePromoNote();
        constraintNotice.textContent = '';
        constraintCaveat.classList.add('d-none');
        setConstraintVisible(constraintTarget.value !== '' || constraintPayBy.value !== '');
        refreshNotice();
        charge?.reset(edit ? t.dataset : {});
    });
}

function initPlanModal() {
    // Ids are prefixed because the insurance Coverage Plans page has a plan
    // modal of its own, and this module is wired from app.js on *every* page:
    // an unprefixed #planModal meant this function found that one, threw on
    // the first control it does not have, and — because a throw at module
    // evaluation abandons the rest of the module — took every window.* helper
    // app.js exports down with it.
    const modal = document.getElementById('debtPlanModal');
    if (!modal) return;

    modal.addEventListener('show.bs.modal', (e) => {
        const t = e.relatedTarget;
        const edit = t.dataset.mode === 'edit';
        const set = (id, value) => {
            document.getElementById(id).value = value;
        };

        document.getElementById('debtPlanModalTitle').textContent = edit ? 'Edit Plan' : 'Add Plan';
        set('debtPlanMethod', edit ? 'PUT' : 'POST');
        document.getElementById('debtPlanForm').action = edit ? `/debt-plans/${t.dataset.id}` : '/debt-plans';
        set('debtPlanName', edit ? t.dataset.name : '');
        set('debtPlanPool', edit ? t.dataset.pool || '' : '');
        set('debtPlanNote', edit ? t.dataset.note || '' : '');
        const rolloverTo = (edit && t.dataset.rolloverTo) || 'all';
        modal.querySelectorAll('input[name="rollover_to"]').forEach((radio) => {
            radio.checked = radio.value === rolloverTo;
        });
    });
}

const offerMoney = new Intl.NumberFormat('en-US', {
    style: 'currency',
    currency: 'USD',
    maximumFractionDigits: 0,
});

const exactMoney = new Intl.NumberFormat('en-US', { style: 'currency', currency: 'USD' });

/**
 * Rows whose checkbox carries the debt id: an unchecked box submits nothing,
 * so its amount input has to be disabled alongside or the server sees an
 * amount with no debt to spend it on.
 */
function syncMultiRow(row) {
    const check = row.querySelector('[data-multi-check]');
    const amount = row.querySelector('[data-multi-amount]');
    if (!check || !amount) return;

    amount.disabled = !check.checked;
    if (!check.checked) amount.value = '';

    const stay = row.querySelector('[data-stay-payment]');
    if (stay && !check.checked) stay.value = '';
}

/** Show only the fields the chosen minimum rule needs, and disable the rest. */
function syncMinimumRule(select) {
    const block = select.closest('.collapse') ?? select.parentElement;

    block.querySelectorAll('[data-minimum-rule-fields]').forEach((set) => {
        const on = set.dataset.minimumRuleFields === select.value;
        set.hidden = !on;
        set.querySelectorAll('input').forEach((input) => {
            input.disabled = !on;
        });
    });
}

/** A typed money field, or null while it is blank or not a number. */
function typedMoney(field) {
    const text = String(field?.value ?? '').replace(/[$,\s]/g, '');
    const amount = Number(text);

    return text === '' || !Number.isFinite(amount) ? null : amount;
}

/**
 * What a ticked balance costs each month and how a partial move divides it:
 * `goes` to the new card, `share` left on the old one, by the balance moved.
 * The mirror of BalanceTransfer::split(), which asks the engine again and so
 * can differ by a little for a debt on a deadline that also has a target or new
 * charges; this is only the hint beside the fields.
 */
function splitPayment(box) {
    const cost = Number(box.dataset.committed ?? 0) || 0;
    const balance = Number(box.dataset.balance ?? 0) || 0;
    const target = Number(box.dataset.target ?? 0) || 0;
    const amount = typedMoney(box.closest('[data-multi-row]')?.querySelector('[data-multi-amount]'));

    if (amount === null || !(balance > 0) || !(amount >= 0) || amount >= balance - target - 0.005) {
        return { cost, share: 0, goes: cost, partial: false, needs: 0 };
    }

    const left = (balance - amount) / balance;
    const share = Math.round(cost * left * 100) / 100;

    return {
        cost,
        share,
        goes: cost - share,
        partial: amount > 0,
        // What a pay-by date still asks of the part that stays.
        needs: (Number(box.dataset.required ?? 0) || 0) * left,
    };
}

const paymentMoved = (box) => splitPayment(box).goes;

/** What the new card requires each month, MinimumRule::required()'s twin. */
function requiredOnNewCard(form, moved) {
    const value = (id) => typedMoney(form.querySelector(`#${id}`)) ?? 0;
    const rule = form.querySelector('#btMinRule')?.value;

    if (rule === 'fixed') return value('btMinFixed');
    if (rule !== 'percent') return 0;

    let fee = Math.max(moved * value('btFeePct') / 100, value('btFeeMin'));
    const cap = typedMoney(form.querySelector('#btFeeMax'));
    if (cap !== null) fee = Math.min(fee, cap);

    return Math.max((moved + fee) * value('btMinPct') / 100, value('btMinFloor'));
}

/**
 * The part of a transfer that stays: ask what the old card is still paid, and
 * say what the two payments come to against today's. Only while part of a
 * balance stays, since a whole move leaves one card and one payment.
 *
 * Each field answers for its own card. A blank one is that card's share, and
 * typing in one never changes the other's placeholder.
 */
function syncTransferPayments(form) {
    let today = 0;
    let staying = 0;
    let going = 0;
    let moved = 0;
    let partial = false;

    form.querySelectorAll('[data-action-fields="balance_transfer"] [data-multi-check]').forEach((box) => {
        const row = box.closest('[data-multi-row]');
        const stayRow = row?.querySelector('[data-stay-row]');
        const field = row?.querySelector('[data-stay-payment]');
        const split = splitPayment(box);
        const asks = box.checked && split.partial;

        stayRow?.classList.toggle('d-none', !asks);
        if (field) {
            field.disabled = !asks;
            field.placeholder = asks ? split.share.toFixed(2) : '';
        }
        if (!box.checked) return;

        today += split.cost;
        going += split.goes;
        moved += typedMoney(row?.querySelector('[data-multi-amount]')) ?? (Number(box.dataset.balance ?? 0) || 0);
        if (asks) {
            partial = true;
            staying += Math.max(typedMoney(field) ?? split.share, split.needs);
        }
    });

    const total = form.querySelector('[data-transfer-total]');
    if (!total) return;

    if (!partial) {
        total.textContent = '';
        return;
    }

    const paid = Math.max(typedMoney(form.querySelector('#btMinimum')) ?? going, requiredOnNewCard(form, moved));
    const together = staying + paid;
    const change = Math.round((together - today) * 100) / 100;
    const compared = Math.abs(change) < 0.01
        ? 'the same as today'
        : `${exactMoney.format(Math.abs(change))} ${change > 0 ? 'more' : 'less'} than today`;

    // TransferPayments::sentence() ends the same way on the plan card.
    total.textContent = `Together ${exactMoney.format(together)} a month, ${compared}.`;
}

/**
 * Show what the ticked balances already cost each month as the planned
 * payment's *placeholder*.
 *
 * It used to write `value`, and that was the bug: MinimumRule::resolve()
 * already falls back to this exact sum when the field is blank, computed live
 * at projection time from whatever those debts cost *now*. Prefilling it stored
 * the figure instead, freezing a live default into what reads on re-open as a
 * deliberate choice — and made the field's own help text ("leave it blank to
 * keep paying exactly that") describe a state the form could not reach.
 *
 * A placeholder posts nothing, so blank survives the round trip and the
 * fallback stays reachable. It also cannot overwrite typing, which is what the
 * old `dataset.touched` guard existed to prevent; that bookkeeping went with
 * the value. An *edit* still sets a real value — a stored figure is a real
 * choice, and only a stored one gets here.
 *
 * @see App\DebtPlanning\MinimumRule
 */
export function seedPlannedPayment(form) {
    const field = form.querySelector('#btMinimum');
    if (!field) return;

    const total = [...form.querySelectorAll('[data-action-fields="balance_transfer"] [data-multi-check]:checked')]
        .reduce((sum, box) => sum + paymentMoved(box), 0);

    field.placeholder = total > 0 ? total.toFixed(2) : '';
    syncTransferPayments(form);
}

/**
 * Show the new-asset fields exactly when the "what this loan pays for" picker
 * says "a new one". They sit in a fieldset that is *disabled* otherwise, so
 * their required inputs neither post nor block saving a debt that names an
 * existing asset or nothing at all. See the asset rule in docs/asset-rules.md.
 */
export function syncAssetPicker(form) {
    const select = form.querySelector('#debtAsset');
    const fields = form.querySelector('#assetNewFields');
    if (!select || !fields) return;

    const isNew = select.value === 'new';
    fields.disabled = !isNew;
    fields.classList.toggle('d-none', !isNew);
}

/**
 * Open or close a transfer's promotional block — the Edit Debt modal's
 * opt-in. The block is a fieldset *disabled* while closed, so its required
 * inputs neither post nor block the save. The one rate that is always asked
 * for reads as the card's APR without a promo and as the rate after it with
 * one, and only then carries the go-to-rate popover.
 */
export function setTransferPromo(form, on) {
    const fields = form.querySelector('#btPromoFields');
    if (!fields) return;

    fields.classList.toggle('d-none', !on);
    fields.disabled = !on;
    form.querySelector('#btPromoAdd')?.classList.toggle('d-none', on);

    const label = form.querySelector('#btGotoLabel');
    if (label) label.textContent = on ? 'Rate after promo' : 'APR';

    const info = form.querySelector('#btGotoInfo');
    if (info) {
        info.hidden = !on;
        if (!on) window.bootstrap?.Popover.getInstance(info)?.hide();
    }
}

function initActionModal() {
    const modal = document.getElementById('actionModal');
    if (!modal) return;

    const form = document.getElementById('actionForm');
    const type = document.getElementById('actionType');

    type.addEventListener('change', () => syncActionFields(form));

    document.getElementById('btPromoAdd')?.addEventListener('click', () => {
        setTransferPromo(form, true);
        document.getElementById('btPromoApr')?.focus();
    });
    document.getElementById('btPromoClear')?.addEventListener('click', () => {
        document.getElementById('btDeferred').checked = false;
        setTransferPromo(form, false);
    });

    // Focus-triggered, the import preview's row-count popover: nothing inside
    // it is clickable, so focus needs no dismiss logic of its own. Contained by
    // the modal, since the scrollable body would clip it.
    const info = document.getElementById('btGotoInfo');
    if (info && window.bootstrap) {
        window.bootstrap.Popover.getOrCreateInstance(info, { trigger: 'focus', container: modal });
    }

    // One delegated change listener for both row kinds and both rule pickers —
    // there is no per-control wiring to redo, which is what keeps the edit
    // branch below a matter of setting values.
    modal.addEventListener('change', (e) => {
        const row = e.target.closest('[data-multi-row]');
        if (row) {
            syncMultiRow(row);
            seedPlannedPayment(form);
        }

        if (e.target.matches('[data-minimum-rule]')) {
            syncMinimumRule(e.target);
            seedPlannedPayment(form);
        }
    });

    // The amounts and both payments feed one running total, so it follows the
    // typing rather than waiting for the field to be left.
    modal.addEventListener('input', (e) => {
        if (e.target.closest('[data-action-fields="balance_transfer"]')) seedPlannedPayment(form);
    });

    modal.addEventListener('show.bs.modal', (e) => {
        const t = e.relatedTarget;
        const edit = t.dataset.mode === 'edit';
        const params = edit ? JSON.parse(t.dataset.params || '{}') : {};

        // Which plan the action joins is the trigger's business; the modal is
        // shared by every plan card on the page.
        form.action = edit ? `/debt-plan-actions/${t.dataset.id}` : `/debt-plans/${t.dataset.plan}/actions`;
        form.reset();

        document.getElementById('actionMethod').value = edit ? 'PUT' : 'POST';
        document.getElementById('actionModalTitle').textContent = edit ? 'Edit Action' : 'Add Action';
        document.getElementById('actionSubmit').textContent = edit ? 'Save' : 'Add';

        // The controller re-validates the posted params against the *stored*
        // type, so the kind cannot change once an action exists. Disabled
        // rather than merely locked: a disabled control is not submitted, and
        // the type it would have sent is the one already on the row.
        type.value = edit ? t.dataset.type : type.options[0].value;
        type.disabled = edit;
        document.getElementById('actionNote').value = edit ? (t.dataset.note || '') : '';

        fillActionFields(form, edit ? t.dataset.type : type.value, params);
        // fillActionFields ticks the source rows programmatically, which fires
        // no `change`, so the placeholder has to be asked for here or an edit
        // would open showing the previous action's figure — or, on the first
        // open, none at all.
        seedPlannedPayment(form);
        syncActionFields(form);
    });

    // A goal's balance is offered as a starting figure and copied on click.
    // Nothing is linked: the number lands in the field and the user owns it.
    modal.addEventListener('click', (e) => {
        const keep = e.target.closest('[data-stay-keep]');
        if (keep) {
            const row = keep.closest('[data-multi-row]');
            const field = row.querySelector('[data-stay-payment]');
            field.value = splitPayment(row.querySelector('[data-multi-check]')).cost.toFixed(2);
            field.dispatchEvent(new Event('input', { bubbles: true }));
            return;
        }

        const seed = e.target.closest('[data-seed-amount]');
        if (!seed) return;
        const target = modal.querySelector(`${seed.dataset.seedTarget}:not([disabled])`)
            ?? modal.querySelector(seed.dataset.seedTarget);
        if (target) {
            target.value = seed.dataset.seedAmount;
            target.dispatchEvent(new Event('input', { bubbles: true }));
        }
    });
}

/**
 * Put a stored action's params back on the form.
 *
 * Both list-shaped params are read in their old scalar spelling too, because
 * that is what every row saved before multi-target existed still carries and
 * what the offer analyzer still writes — App\DebtPlanning\Actions read them
 * the same way.
 */
export function fillActionFields(form, type, params) {
    const set = (id, value) => {
        const field = document.getElementById(id);
        if (field) field.value = value ?? '';
    };

    // Every row starts unticked and disabled; the loops below tick what the
    // action names. form.reset() restores checked state but not `disabled`.
    form.querySelectorAll('[data-multi-row]').forEach((row) => {
        const check = row.querySelector('[data-multi-check]');
        if (check) check.checked = false;
        syncMultiRow(row);
    });
    const tick = (prefix, entries) => {
        entries.forEach((entry) => {
            const check = document.getElementById(`${prefix}${entry.debt_id}`);
            if (!check) return;
            check.checked = true;
            const row = check.closest('[data-multi-row]');
            syncMultiRow(row);
            const amount = row.querySelector('[data-multi-amount]');
            if (amount) amount.value = entry.amount ?? '';
            const stay = row.querySelector('[data-stay-payment]');
            if (stay) stay.value = entry.stay_payment ?? '';
        });
    };

    // Rows keep their markup index rather than being reindexed (the multi-debt
    // action rule in docs/debt-rules.md), so an action saved with a gap in its
    // ticked rows — the first debt in the list left unticked, or any ticked
    // set that isn't contiguous from 0 — comes back from json_encode() as a
    // JSON *object*, not an array. Object.values() reads either shape.
    const listed = (params, key, idKey) => {
        const raw = params[key];
        const entries = raw && typeof raw === 'object' ? Object.values(raw) : [];
        if (entries.length) return entries;
        return params[idKey] ? [{ debt_id: params[idKey], amount: params.amount ?? null }] : [];
    };

    if (type === 'balance_transfer') {
        tick('btSrc', listed(params, 'sources', 'from_debt_id'));
        set('btName', params.name ?? 'Transferred balance');
        set('btFeePct', params.fee_pct ?? 3);
        set('btFeeMin', params.fee_min);
        set('btFeeMax', params.fee_max);
        // Every row saved before the promo was optional carries one, so they
        // all reopen with it showing; a new action starts without, its fields
        // pre-filled with the usual offer for when "Add" is pressed.
        const promo = params.promo_months != null || params.promo_apr_pct != null;
        set('btPromoMonths', params.promo_months ?? 12);
        set('btPromoApr', params.promo_apr_pct ?? 0);
        set('btGotoApr', params.goto_apr_pct);
        document.getElementById('btDeferred').checked = promo && Boolean(params.deferred_interest);
        setTransferPromo(form, promo);
        // A stored figure is a real choice and renders as a value; a blank one
        // stays blank and picks up seedPlannedPayment()'s placeholder instead.
        set('btMinimum', params.minimum_payment);
        fillMinimumRule('bt', params);
    } else if (type === 'lump_sum') {
        tick('lsTgt', listed(params, 'targets', 'debt_id'));
    } else if (type === 'rate_change') {
        set('rcDebt', params.debt_id);
        set('rcApr', params.apr_pct);
        set('rcMinimum', params.minimum_payment);
        set('rcFee', params.fee);
    } else if (type === 'new_debt') {
        set('ndName', params.name);
        set('ndBalance', params.balance);
        set('ndApr', params.apr_pct);
        set('ndMinimum', params.minimum_payment);
        set('ndFee', params.fee);
        fillMinimumRule('nd', params);
    }
}

function fillMinimumRule(prefix, params) {
    const select = document.getElementById(`${prefix}MinRule`);
    if (!select) return;

    select.value = params.minimum_rule ?? 'none';
    const fixed = document.getElementById(`${prefix}MinFixed`);
    const pct = document.getElementById(`${prefix}MinPct`);
    const floor = document.getElementById(`${prefix}MinFloor`);
    if (fixed) fixed.value = params.minimum_fixed ?? '';
    if (pct) pct.value = params.minimum_pct ?? 1;
    if (floor) floor.value = params.minimum_floor ?? 25;

    syncMinimumRule(select);
}

/**
 * The offer analyzer's form, and each screen of its walk-through: swap the
 * fieldset for the kind of offer, and let a savings balance seed the lump sum.
 *
 * Same show-and-disable contract as the action modal above, for the same
 * reason — a hidden input still posts, and the server's rules differ by kind
 * (a promo window belongs to a transfer, a term to a loan). The initial state
 * is server-rendered, so nothing flashes the wrong fieldset before this runs;
 * this only handles the change.
 */
function initOfferForm() {
    const form = document.getElementById('offerForm');
    if (!form) return;

    const kind = form.querySelector('#anKind');
    const minimums = form.querySelector('[data-source-minimums]');

    // What the ticked balances already cost between them, which is exactly what
    // MinimumRule falls back to for the new card. Said out loud here because the
    // analyzer posts no minimum_payment at all — the figure is derived, and a
    // derived figure nobody can see reads as one nobody chose.
    const syncMinimums = () => {
        if (!minimums) return;

        const boxes = [...form.querySelectorAll('[data-multi-check]:checked')];
        const total = boxes.reduce((sum, box) => sum + Number(box.dataset.committed ?? 0), 0);

        const moved = boxes.reduce((sum, box) => sum + paymentMoved(box), 0);

        // A loan is its own contract, but the line has always described the
        // transfer, whose payment is the one nobody is asked for.
        const kindField = form.querySelector('[name="offer_kind"]');
        const later = kindField?.value === 'balance_transfer'
            ? ' You can change that split once this is saved as a plan.'
            : '';
        const paid = moved < total - 0.005
            ? `; the new account would take ${offerMoney.format(moved)} of that, by the share that moves.${later}`
            : `, which is what the new account would be paid.`;

        minimums.textContent = boxes.length === 0
            ? ''
            : boxes.length === 1
                ? `This balance costs ${offerMoney.format(total)} a month${paid}`
                : `These ${boxes.length} balances cost ${offerMoney.format(total)} a month `
                  + `between them${paid}`;
    };

    const sync = () => {
        if (!kind) return;
        form.querySelectorAll('[data-offer-fields]').forEach((set) => {
            const on = set.dataset.offerFields === kind.value;
            set.classList.toggle('d-none', !on);
            set.disabled = !on;
        });
        form.querySelectorAll('[data-offer-note]').forEach((note) => {
            note.classList.toggle('d-none', note.dataset.offerNote !== kind.value);
        });
        form.querySelectorAll('[data-offer-label]').forEach((label) => {
            label.hidden = label.dataset.offerLabel !== kind.value;
        });
    };

    // The walk-through's screens share this form's id for the minimums line
    // and the savings buttons, but the kind is chosen on its intro and there
    // is no select to follow. A throw here would abandon every initialiser
    // after this one (the page-module rule).
    kind?.addEventListener('change', () => {
        sync();
        syncMinimums();
    });

    form.addEventListener('change', (e) => {
        if (!e.target.matches('[data-multi-check]')) return;
        syncMultiRow(e.target.closest('[data-multi-row]'));
        syncMinimums();
    });

    form.addEventListener('input', (e) => {
        if (e.target.matches('[data-multi-amount]')) syncMinimums();
    });

    syncMinimums();

    // A goal's balance is offered as a starting figure and copied on click.
    // Nothing is linked: the number lands in the field and the user owns it.
    form.addEventListener('click', (e) => {
        const seed = e.target.closest('[data-seed-amount]');
        if (!seed) return;
        const target = form.querySelector(seed.dataset.seedTarget);
        if (target) {
            target.value = seed.dataset.seedAmount;
            target.dispatchEvent(new Event('input', { bubbles: true }));
        }
    });

    // "Add to this offer", from a row in the per-debt table. It ticks the box
    // and re-submits, so the answer that comes back is the same analysis with a
    // bigger selection rather than a joint figure assembled in the browser —
    // the offer-against-each-debt rule holds either way.
    document.addEventListener('click', (e) => {
        const add = e.target.closest('[data-add-source]');
        if (!add) return;

        const box = form.querySelector(`[data-multi-check][value="${add.dataset.addSource}"]`);
        if (!box) return;

        box.checked = true;
        syncMultiRow(box.closest('[data-multi-row]'));
        form.requestSubmit();
    });
}

function initPlanSettings() {
    // Picking where finished payments go saves at once, with whatever the
    // amount and the rate beside it hold.
    const form = document.getElementById('planSettingsForm');
    if (!form) return;

    form.addEventListener('change', (e) => {
        if (e.target.name === 'rollover_to') form.requestSubmit();
    });
}

export function initDebtAdvisor() {
    initDebtModal();
    initPlanModal();
    initActionModal();
    initOfferForm();
    initPlanSettings();
}
