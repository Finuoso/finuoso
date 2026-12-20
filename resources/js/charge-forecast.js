// The edit-debt modal's ongoing-charges control.
//
// Its own module rather than more of debt-advisor.js for two reasons: that file
// is already four modals long, and the arithmetic here is the browser half of a
// rule worth pinning (charge-forecast.test.js). It owns no network of its own —
// the caller hands it a fetcher — so the tests need neither a server nor jsdom's
// missing fetch.
//
// **The whole of the charge-basis rule is the `basis`/`pct` split.** The figure
// the engine stores is basis × pct, and BOTH are posted, so re-opening renders
// the same dial against the same basis and pressing Save writes the number it
// read. If only the percentage were stored, "reduced to 40%" would be re-applied
// to a *fresh* reading on the next save — so a user who set 40% and then really
// did cut their spending would watch the app trim another 40% off the reduced
// figure, and again the time after that. Re-basing is therefore always an
// explicit click on one of the two claim buttons, never a side effect of saving.
//
// The one exception is a dial opened with **no** stored basis: the first
// reading draws a claim as chosen, so that claim's figure is taken as the
// basis there and then. Before this, the screen showed *Typical month* active
// and *Same as recent* ticked while the basis stayed 0, so Save wrote nothing
// and a reader who trusted the screen lost the forecast. Seeding is not a
// re-base — there was no basis to move — and it is still the observation's
// own figure, which is all the rule asks.

import { cleanMoneyValue, formatMoney } from './money-input';

/**
 * @param {object} els  the modal's charge elements, by id
 * @param {(accountId: string) => Promise<object>} fetchObservation
 */
export function createChargeForecast(els, fetchObservation) {
    const state = {
        observation: null,
        notice: null,
        basis: 0,
        pct: 100,
        stat: 'median',
        manual: false,
        // Guards against a slow reading for account A landing after the user
        // has switched to account B. Compared rather than aborted because a
        // stale response is harmless as long as nothing renders it.
        request: 0,
    };

    const offersClaims = () =>
        Boolean(state.observation?.meaningful) && !state.observation.transactor;

    const describeClaim = () => {
        els.claimBlurb.textContent = state.stat === 'median'
            ? 'The middle month, so one unusual month does not set your plan.'
            : 'Every month averaged, so occasional big purchases stay in the figure.';
    };

    const show = (el, visible) => el?.classList.toggle('d-none', !visible);

    const setOpen = (open) => {
        show(els.fields, open);
        show(els.add, !open);
    };

    /** basis × pct, the figure the server will store. */
    const figure = () => Math.round(state.basis * state.pct) / 100;

    const writeHidden = () => {
        // All three travel together: the server rejects charge_pct/charge_stat
        // outright when the debt has no linked account, so a stale "100"/
        // "median" left over from writeHidden's old unconditional write was
        // enough to 422 a plain balance edit on an unlinked debt.
        const active = state.basis > 0;
        els.basis.value = active ? state.basis.toFixed(2) : '';
        els.pctField.value = active ? String(state.pct) : '';
        els.stat.value = active ? state.stat : '';
    };

    const renderStrip = () => {
        const months = state.observation?.months ?? [];
        els.strip.textContent = '';
        show(els.strip, months.length > 0);
        show(els.range, months.length > 0);
        if (months.length === 0) return;

        // Bars are drawn against the window's own peak rather than a fixed
        // scale: the reader is being asked whether the months are *even*, and
        // that shape is the same question at any absolute size.
        const peak = Math.max(...months.map((m) => m.charged), 1);
        months.forEach((m) => {
            const bar = document.createElement('span');
            bar.className = 'charge-bar';
            bar.style.height = `${Math.max(2, (m.charged / peak) * 100)}%`;
            bar.title = `${m.label}: ${formatMoney(m.charged)}`;
            els.strip.append(bar);
        });

        els.range.textContent = `${months.length} complete months, `
            + `${formatMoney(state.observation.low)} to ${formatMoney(state.observation.high)}`;
    };

    const renderClaims = () => {
        const observation = state.observation;
        const offer = offersClaims();
        show(els.claims, offer);
        show(els.dial, offer && !state.manual);
        show(els.claimBlurb, offer);
        if (!offer) return;

        els.claims.querySelectorAll('[data-charge-claim]').forEach((button) => {
            const stat = button.dataset.chargeClaim;
            button.querySelector('[data-charge-claim-value]').textContent =
                `${formatMoney(observation[stat])}/mo`;
            // The active mark follows the stat, not the figure: two claims can
            // land on the same dollar figure on a flat card, and the button
            // that produced the basis is still the one that should read chosen.
            button.classList.toggle('active', !state.manual && state.stat === stat);
        });
    };

    const renderResult = () => {
        const amount = figure();
        show(els.result, state.basis > 0);
        if (state.basis <= 0) return;

        els.result.innerHTML = '';
        const strong = document.createElement('strong');
        strong.textContent = `${formatMoney(amount)}/mo`;
        els.result.append(strong, document.createTextNode(
            amount > 0
                ? ' will be added to this card each month in your projections.'
                : ' — this card is treated as frozen in your projections.',
        ));
    };

    const renderNotice = () => {
        const notice = state.notice;
        show(els.loading, false);
        if (!notice) {
            show(els.caveat, false);
            return;
        }
        els.caveat.textContent = notice.text + (notice.caveat ? ` ${notice.caveat}` : '');
        show(els.caveat, true);
        els.caveat.className = `form-text mt-1 text-${notice.level === 'warning' ? 'warning' : 'body'}-emphasis`;
    };

    const renderCategories = () => {
        const rows = state.observation?.top_categories ?? [];
        const offer = Boolean(state.observation?.meaningful);
        show(els.categories, offer && rows.length > 0);
        if (!offer || rows.length === 0) return;

        // Recognized interest is already out of the figure, and the notice above
        // says how much (ChargeNotice::interestNote). What is left here is
        // what a reader can still find: an annual fee, or an interest line
        // under a name the app does not know, which the dial can turn down.
        els.categories.textContent = 'Mostly: '
            + rows.map((r) => `${r.name} (${formatMoney(r.total)})`).join(', ')
            + '. If a fee or an interest charge is in this list, turn the figure down to leave it out.';
    };

    const renderDial = () => {
        els.same.checked = state.pct === 100;
        els.frozen.checked = state.pct === 0;
        els.reduced.checked = state.pct > 0 && state.pct < 100;
        if (els.reduced.checked) els.pctInput.value = String(state.pct);
        show(els.manual, state.manual);
        els.manualToggle.textContent = state.manual
            ? 'Use the reading instead'
            : 'Set the figure myself';
    };

    const render = () => {
        renderStrip();
        renderClaims();
        renderDial();
        renderResult();
        renderNotice();
        renderCategories();
        writeHidden();
    };

    // ---- events -----------------------------------------------------------

    els.add.addEventListener('click', () => {
        setOpen(true);
        load();
    });

    els.clear.addEventListener('click', () => {
        state.basis = 0;
        state.pct = 100;
        state.manual = false;
        els.manualInput.value = '';
        setOpen(false);
        writeHidden();
    });

    els.claims.addEventListener('click', (e) => {
        const button = e.target.closest('[data-charge-claim]');
        if (!button || !state.observation) return;
        // The one place a basis moves. Everything else here changes what is
        // *taken of* it.
        state.stat = button.dataset.chargeClaim;
        state.basis = state.observation[state.stat];
        state.manual = false;
        describeClaim();
        render();
    });

    [els.same, els.frozen].forEach((radio) => {
        radio.addEventListener('change', () => {
            state.pct = Number(radio.value);
            render();
        });
    });

    const takeCustomPct = () => {
        const value = Math.max(1, Math.min(99, Math.round(Number(els.pctInput.value) || 0)));
        els.pctInput.value = String(value);
        state.pct = value;
        render();
    };
    els.reduced.addEventListener('change', takeCustomPct);
    els.pctInput.addEventListener('input', () => {
        els.reduced.checked = true;
        takeCustomPct();
    });

    els.manualToggle.addEventListener('click', () => {
        state.manual = !state.manual;
        if (state.manual) {
            els.manualInput.value = figure() > 0 ? figure().toFixed(2) : '';
        } else if (state.observation?.meaningful) {
            state.basis = state.observation[state.stat];
            state.pct = 100;
        }
        render();
        if (state.manual) els.manualInput.focus();
    });

    els.manualInput.addEventListener('input', () => {
        // A typed figure is its own basis at 100% — the honest record of a
        // number that came from the user rather than from the ledger, and the
        // shape that makes re-saving it idempotent for free.
        state.basis = Number(cleanMoneyValue(els.manualInput.value)) || 0;
        state.pct = 100;
        renderResult();
        writeHidden();
    });

    // ---- loading ----------------------------------------------------------

    async function load() {
        const accountId = els.account?.value ?? '';
        if (!accountId) return;

        const token = ++state.request;
        show(els.loading, true);
        try {
            const data = await fetchObservation(accountId);
            if (token !== state.request) return;
            state.observation = data.observation;
            state.notice = data.notice;
            // What the screen is about to draw as chosen is what Save posts.
            // Only on an empty dial: a stored basis is never re-read (the rule).
            if (state.basis <= 0 && !state.manual && offersClaims()) {
                state.basis = state.observation[state.stat];
                describeClaim();
            }
        } catch {
            if (token !== state.request) return;
            state.observation = null;
            state.notice = {
                level: 'warning',
                text: "Couldn't read this card's recent months just now.",
                caveat: null,
            };
        }
        render();
    }

    /**
     * Re-seed from a debt row's data attributes on modal open.
     *
     * The stored basis and percentage are what get rendered, never a fresh
     * reading — that is the charge-basis rule's whole point. The reading is
     * fetched alongside so the block can *say* the ledger has moved, which is a
     * different thing from silently moving with it.
     */
    function reset(dataset) {
        const linked = (dataset?.account ?? '') !== '';
        show(els.section, linked);

        state.observation = null;
        state.notice = null;
        state.manual = false;
        state.basis = Number(dataset?.chargeBasis ?? 0) || 0;
        state.pct = dataset?.chargePct === undefined ? 100 : Number(dataset.chargePct);
        state.stat = dataset?.chargeStat || 'median';
        els.manualInput.value = '';
        els.claimBlurb.textContent = '';

        setOpen(linked && state.basis > 0);
        render();
        if (linked && state.basis > 0) load();
    }

    /** The linked account changed, so any reading and any figure taken from it are void. */
    function accountChanged() {
        const linked = (els.account?.value ?? '') !== '';
        show(els.section, linked);
        state.observation = null;
        state.notice = null;
        state.basis = 0;
        state.pct = 100;
        state.manual = false;
        els.manualInput.value = '';
        setOpen(false);
        writeHidden();
    }

    return { reset, accountChanged, figure };
}
