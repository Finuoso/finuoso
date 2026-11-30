// The browser half of the charge-basis rule.
//
// The one case that matters most here is idempotence: re-opening the modal on a
// stored figure and saving it again must post the same figure. Everything else
// in this module is display; that case is the whole reason the basis is stored
// alongside the percentage rather than the dollar result alone.

import { afterEach, beforeEach, describe, expect, test } from 'vitest';
import { createChargeForecast } from './charge-forecast';

const OBSERVATION = {
    account_id: 7,
    months: [
        { month: '2026-01', label: 'Jan 2026', charged: 300 },
        { month: '2026-02', label: 'Feb 2026', charged: 280 },
        { month: '2026-03', label: 'Mar 2026', charged: 1240 },
        { month: '2026-04', label: 'Apr 2026', charged: 255 },
        { month: '2026-05', label: 'May 2026', charged: 301 },
        { month: '2026-06', label: 'Jun 2026', charged: 288 },
    ],
    median: 294,
    mean: 444,
    low: 255,
    high: 1240,
    total: 2664,
    gross_charges: 2664,
    opening_owed: 6000,
    closing_owed: 4200,
    reduction: 1800,
    top_categories: [{ name: 'Groceries', total: 900 }],
    meaningful: true,
    transactor: false,
};

function mount(observation = OBSERVATION) {
    document.body.innerHTML = `
        <select id="acct"><option value="7" selected>Card</option></select>
        <div id="section"><div id="fields" class="d-none">
            <p id="loading"></p>
            <div id="strip"></div><p id="range"></p>
            <div id="claims">
                <button data-charge-claim="median"><span data-charge-claim-value></span></button>
                <button data-charge-claim="mean"><span data-charge-claim-value></span></button>
            </div>
            <div id="claimBlurb"></div>
            <fieldset id="dial">
                <input type="radio" name="d" id="same" value="100">
                <input type="radio" name="d" id="reduced" value="custom">
                <input type="number" id="pct" value="50">
                <input type="radio" name="d" id="frozen" value="0">
            </fieldset>
            <p id="result"></p>
            <button id="manualToggle"></button>
            <div id="manual" class="d-none"><input id="manualInput"></div>
            <div id="categories"></div><div id="caveat"></div>
            <input type="hidden" id="basis"><input type="hidden" id="pctField">
            <input type="hidden" id="stat">
        </div><button id="add"></button><button id="clear"></button></div>`;

    const el = (id) => document.getElementById(id);
    const els = {
        account: el('acct'), section: el('section'), fields: el('fields'),
        add: el('add'), clear: el('clear'), loading: el('loading'), strip: el('strip'),
        range: el('range'), claims: el('claims'), claimBlurb: el('claimBlurb'),
        dial: el('dial'), same: el('same'), reduced: el('reduced'), frozen: el('frozen'),
        pctInput: el('pct'), result: el('result'), manualToggle: el('manualToggle'),
        manual: el('manual'), manualInput: el('manualInput'), categories: el('categories'),
        caveat: el('caveat'), basis: el('basis'), pctField: el('pctField'), stat: el('stat'),
    };

    const forecast = createChargeForecast(els, async () => ({
        observation, notice: null,
    }));

    return { els, forecast };
}

/** What the form would actually post right now. */
const posted = (els) => ({
    basis: els.basis.value,
    pct: els.pctField.value,
    stat: els.stat.value,
});

afterEach(() => {
    document.body.innerHTML = '';
});

describe('the charge-basis rule', () => {
    test('a stored figure re-opens on its stored basis and percentage', async () => {
        const { els, forecast } = mount();

        forecast.reset({ account: '7', chargeBasis: '294', chargePct: '40', chargeStat: 'median' });
        await Promise.resolve();

        expect(posted(els)).toEqual({ basis: '294.00', pct: '40', stat: 'median' });
        expect(forecast.figure()).toBe(117.6);
    });

    test('re-opening and re-posting does not compound the percentage', async () => {
        // The defect this whole split exists to prevent. If the dial were
        // stored as a percentage alone and re-applied to a fresh reading, a
        // user who set 40% and then really did cut their spending would watch
        // the app trim another 40% off the reduced figure, and again after that.
        const { els, forecast } = mount({ ...OBSERVATION, median: 117.6, mean: 117.6 });

        forecast.reset({ account: '7', chargeBasis: '294', chargePct: '40', chargeStat: 'median' });
        await Promise.resolve();
        await Promise.resolve();

        expect(posted(els).basis).toBe('294.00');
        expect(forecast.figure()).toBe(117.6);
    });

    test('only a claim click moves the basis', async () => {
        const { els, forecast } = mount();

        forecast.reset({ account: '7', chargeBasis: '294', chargePct: '100', chargeStat: 'median' });
        await Promise.resolve();
        await Promise.resolve();

        els.claims.querySelector('[data-charge-claim="mean"]').click();

        expect(posted(els)).toEqual({ basis: '444.00', pct: '100', stat: 'mean' });
        expect(forecast.figure()).toBe(444);
    });

    test('an empty dial posts the claim it draws as chosen', async () => {
        // The defect: Typical month drew active and Same as recent ticked, but
        // the basis stayed 0 until a claim was clicked, so Save wrote nothing.
        const { els, forecast } = mount();

        forecast.reset({ account: '7' });
        els.add.click();
        await Promise.resolve();
        await Promise.resolve();

        const median = els.claims.querySelector('[data-charge-claim="median"]');
        expect(median.classList.contains('active')).toBe(true);
        expect(els.same.checked).toBe(true);
        expect(posted(els)).toEqual({ basis: '294.00', pct: '100', stat: 'median' });
        expect(els.result.classList.contains('d-none')).toBe(false);
        expect(els.claimBlurb.textContent).not.toBe('');
    });

    test('an empty dial with no claim on offer still posts nothing', async () => {
        for (const observation of [
            { ...OBSERVATION, transactor: true },
            { ...OBSERVATION, meaningful: false },
        ]) {
            const { els, forecast } = mount(observation);

            forecast.reset({ account: '7' });
            els.add.click();
            await Promise.resolve();
            await Promise.resolve();

            expect(posted(els)).toEqual({ basis: '', pct: '', stat: '' });
        }
    });
});

describe('the dial', () => {
    test('frozen is a real zero that keeps its basis', async () => {
        const { els, forecast } = mount();

        forecast.reset({ account: '7', chargeBasis: '294', chargePct: '100', chargeStat: 'median' });
        await Promise.resolve();

        els.frozen.checked = true;
        els.frozen.dispatchEvent(new Event('change'));

        // The basis survives so re-opening still shows what the card has been
        // seeing beside the user's decision to stop.
        expect(posted(els)).toEqual({ basis: '294.00', pct: '0', stat: 'median' });
        expect(forecast.figure()).toBe(0);
    });

    test('a custom percentage is clamped to the dial the markup offers', async () => {
        const { els, forecast } = mount();

        forecast.reset({ account: '7', chargeBasis: '200', chargePct: '100', chargeStat: 'median' });
        await Promise.resolve();

        els.pctInput.value = '400';
        els.pctInput.dispatchEvent(new Event('input'));

        expect(els.pctInput.value).toBe('99');
        expect(forecast.figure()).toBe(198);
    });

    test('typing in the percentage box selects its radio', async () => {
        const { els, forecast } = mount();

        forecast.reset({ account: '7', chargeBasis: '200', chargePct: '100', chargeStat: 'median' });
        await Promise.resolve();

        els.pctInput.value = '25';
        els.pctInput.dispatchEvent(new Event('input'));

        expect(els.reduced.checked).toBe(true);
        expect(forecast.figure()).toBe(50);
    });
});

describe('the escape hatch', () => {
    test('a typed figure becomes its own basis at 100%', async () => {
        const { els, forecast } = mount();

        forecast.reset({ account: '7', chargeBasis: '294', chargePct: '40', chargeStat: 'median' });
        await Promise.resolve();

        els.manualToggle.click();
        els.manualInput.value = '175';
        els.manualInput.dispatchEvent(new Event('input'));

        // 100% of itself, which is what makes re-saving it idempotent for free
        // and is the honest record of a figure that came from the user.
        expect(posted(els)).toEqual({ basis: '175.00', pct: '100', stat: 'median' });
        expect(forecast.figure()).toBe(175);
    });

    test('a transactor gets the finding rather than the dial, and can still type', async () => {
        const { els, forecast } = mount({ ...OBSERVATION, transactor: true });

        forecast.reset({ account: '7', chargeBasis: '294', chargePct: '100', chargeStat: 'median' });
        await Promise.resolve();
        await Promise.resolve();

        expect(els.claims.classList.contains('d-none')).toBe(true);
        expect(els.dial.classList.contains('d-none')).toBe(true);

        // Narrowing what the app offers is not the same as deciding for the
        // user, which only holds while this path exists.
        els.manualToggle.click();
        els.manualInput.value = '60';
        els.manualInput.dispatchEvent(new Event('input'));

        expect(forecast.figure()).toBe(60);
    });
});

describe('linking', () => {
    test('the block is hidden for a debt with no linked account', () => {
        const { els, forecast } = mount();

        forecast.reset({});

        expect(els.section.classList.contains('d-none')).toBe(true);
        expect(posted(els).basis).toBe('');
    });

    test('changing the account voids the figure it was read from', async () => {
        const { els, forecast } = mount();

        forecast.reset({ account: '7', chargeBasis: '294', chargePct: '40', chargeStat: 'median' });
        await Promise.resolve();
        expect(posted(els).basis).toBe('294.00');

        forecast.accountChanged();

        // A forecast belongs to the card it was read from; carrying it onto a
        // different one would project one card's spending onto another. All
        // three hidden fields clear together — a stale pct/stat left behind
        // is exactly what the server rejects as prohibited on an unlinked debt.
        expect(posted(els)).toEqual({ basis: '', pct: '', stat: '' });
        expect(els.fields.classList.contains('d-none')).toBe(true);
    });

    test('clearing drops the forecast and closes the block', async () => {
        const { els, forecast } = mount();

        forecast.reset({ account: '7', chargeBasis: '294', chargePct: '40', chargeStat: 'median' });
        await Promise.resolve();

        els.clear.click();

        expect(posted(els).basis).toBe('');
        expect(els.fields.classList.contains('d-none')).toBe(true);
    });
});

describe('the month strip', () => {
    test('bars are drawn against the window peak', async () => {
        const { els, forecast } = mount();

        forecast.reset({ account: '7', chargeBasis: '294', chargePct: '100', chargeStat: 'median' });
        await Promise.resolve();
        await Promise.resolve();

        const bars = els.strip.querySelectorAll('.charge-bar');
        expect(bars).toHaveLength(6);
        // The $1,240 month is the peak and pins the scale.
        expect(bars[2].style.height).toBe('100%');
        expect(els.range.textContent).toContain('6 complete months');
    });
});
