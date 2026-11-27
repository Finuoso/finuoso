// The Monte Carlo run behind the retirement Overview's chart: a course picker,
// a button, and the sentence underneath saying what the run found.
//
// WHY THIS IS A BUTTON
//
// Everything else on this chart is affine in both sliders, so the server ships
// coefficients and retirement-chart.js recomposes a curve on every drag with no
// round trip. A percentile of a distribution of paths is not a path and is not
// affine in anything: the fan is a set of fixed values belonging to exactly the
// contribution and spend it was run at. So it cannot follow a handle, and the
// only honest interaction is an explicit run whose answer is thrown away the
// moment an input moves. Leaving a stale fan on screen would be drawing an
// answer to a question nobody asked.
//
// That is also why it is not a view preference. `retirement.show_band` used to
// hide the old best/worst-case band with one CSS rule, because that band shipped
// with the series either way. Nothing here can work like that.
//
// THE EVENT CONTRACT
//
// The fourth module on this page, and it reaches into none of the others:
//
//   retirement:change      in, from the chart — a handle moved, so clear
//   retirement:reset       in, from the form's Reset button — clear
//   retirement:simulation  out, to the chart  {course, p10, p50, p90} or null
//
// See the Monte Carlo rule in docs/retirement-rules.md.

const money = new Intl.NumberFormat('en-US', {
    style: 'currency', currency: 'USD', maximumFractionDigits: 0,
});

/**
 * @param {object} els        picker, button and readout, already resolved
 * @param {function} fetchRun (params) => Promise<payload>
 *
 * The fetcher is injected rather than imported, the arrangement
 * charge-forecast.js uses: it is what lets the tests drive this module with
 * neither a server nor jsdom's absent fetch.
 */
export function createRetirementSimulation(els, fetchRun) {
    const { picker, button, readout } = els;

    if (!picker || !button || !readout) return null;

    const state = {
        // Bumped on every run. A response whose token is stale is dropped rather
        // than aborted — the same guard charge-forecast.js uses, and for the
        // same reason: a late answer is harmless as long as nothing renders it.
        request: 0,
        // Runs already made, keyed by course + both figures. Dragging a handle
        // away and back is the common motion on this page, and it should not
        // cost a second of server time to undo an experiment.
        memo: new Map(),
        contribution: null,
        spend: null,
        // True once a fan has been drawn and then invalidated, which is the only
        // state the button's label distinguishes.
        stale: false,
        running: false,
    };

    const key = () => `${picker.value}|${state.contribution}|${state.spend}`;

    const setLabel = () => {
        button.textContent = state.running
            ? 'Simulating…'
            : (state.stale ? button.dataset.labelStale : button.dataset.labelIdle);
        button.disabled = state.running;
    };

    const clear = ({ stale }) => {
        document.dispatchEvent(new CustomEvent('retirement:simulation', { detail: null }));

        readout.hidden = true;
        readout.replaceChildren();

        state.stale = stale;
        setLabel();
    };

    const show = (payload) => {
        document.dispatchEvent(new CustomEvent('retirement:simulation', {
            detail: {
                course: payload.course,
                p10: payload.p10,
                p50: payload.p50,
                p90: payload.p90,
            },
        }));

        readout.replaceChildren(...describe(payload));
        readout.hidden = false;

        state.stale = false;
        setLabel();
    };

    const run = async () => {
        const cached = state.memo.get(key());

        if (cached) {
            show(cached);

            return;
        }

        const token = ++state.request;

        state.running = true;
        setLabel();

        try {
            const payload = await fetchRun({
                course: picker.value,
                monthly_contribution: state.contribution,
                retirement_spend_monthly: state.spend,
            });

            if (token !== state.request) return;

            state.memo.set(key(), payload);
            show(payload);
        } catch (err) {
            if (token !== state.request) return;

            readout.replaceChildren(error(err));
            readout.hidden = false;
            state.stale = true;
        } finally {
            if (token === state.request) {
                state.running = false;
                setLabel();
            }
        }
    };

    button.addEventListener('click', run);

    // A different course is a different question, so whatever is drawn stops
    // being an answer to it.
    picker.addEventListener('change', () => clear({ stale: state.stale || !readout.hidden }));

    document.addEventListener('retirement:change', (event) => {
        const contribution = event.detail?.contribution ?? null;
        const spend = event.detail?.spend ?? null;

        // The first retirement:change arrives during the chart's own setup, at
        // the handles' opening positions, and is how this module learns where
        // they are at all — so it must record the figures without treating the
        // opening state as a change worth clearing for.
        const moved = state.contribution !== null
            && (contribution !== state.contribution || spend !== state.spend);

        state.contribution = contribution;
        state.spend = spend;

        if (moved) clear({ stale: !readout.hidden || state.stale });
    });

    document.addEventListener('retirement:reset', () => clear({ stale: false }));

    setLabel();

    return { run, state };
}

/**
 * The sentence, built as elements rather than markup.
 *
 * The success rate leads because it is the one figure here that describes whole
 * futures rather than a year taken on its own — see MonteCarloOutcome. The
 * course name leads *it*, because "43% of futures" means nothing until the
 * reader knows which course was run, and prefixing it reads better than
 * appending "on the Steady" — a strategy is named, not "the"-d, while the
 * current course is.
 *
 * Every clause below is its own sentence rather than a comma-joined list. The
 * two depletion years run typical-then-worst and so descend (2075, then 2064),
 * which as a list looked like a mistake and as two sentences reads as what it
 * is.
 *
 * @return {Array<Node>}
 */
function describe(payload) {
    const rate = Math.round((payload.success_rate ?? 0) * 100);
    const trials = payload.trials ?? 0;

    const lead = document.createElement('p');
    lead.className = 'mb-1';

    const course = document.createElement('span');
    course.className = 'text-body-secondary';
    course.textContent = `${payload.label} — `;
    lead.append(course);

    const strong = document.createElement('strong');
    strong.className = rate >= 80 ? 'text-success' : (rate >= 50 ? 'text-warning-emphasis' : 'text-danger');
    strong.textContent = `${rate}%`;
    lead.append(strong);

    lead.append(document.createTextNode(
        ` of ${trials.toLocaleString('en-US')} simulated futures still had money at age ${payload.final_age}.`,
    ));

    const detail = document.createElement('p');
    detail.className = 'form-text mb-0';

    const sentences = [];

    if (payload.median_depletion_year) {
        sentences.push(`The typical future ran out in ${payload.median_depletion_year}.`);
    }

    if (payload.early_depletion_year) {
        sentences.push(`In the worst tenth it was gone by ${payload.early_depletion_year}.`);
    }

    // Said plainly because the natural misreading is the wrong one: the shaded
    // edges are the 10th and 90th percentile *in each year separately*, and no
    // single simulation traces either of them from end to end.
    sentences.push('The shading is the middle 80% of those futures in each year, not a best and a worst path.');
    // "the rate you expect to compound at", not "the expected rate", because the
    // draws are centered so the *median* future grows at the figure on the
    // account rather than so the average of them does. See ReturnSequence.
    //
    // Both σs, because they are two different numbers and only the first was
    // ever quoted — which left the drawdown half of the fan, the half a bad
    // sequence does the most damage in, looking like it came from the other.
    // They are only worth separating when they actually differ; a course that
    // does not change its allocation at retirement says one number once.
    sentences.push(
        payload.drawdown_volatility_pct === payload.volatility_pct
            ? `Returns are drawn with ${payload.volatility_pct}% a year of ups and downs around the rate you expect to compound at.`
            : `Returns are drawn with ${payload.volatility_pct}% a year of ups and downs around the rate you `
                + `expect to compound at, and ${payload.drawdown_volatility_pct}% after you retire.`,
    );

    detail.textContent = sentences.join(' ');

    return [lead, detail, assumptions(payload)];
}

/**
 * What the run took as given, in one muted line under the result.
 *
 * It lives inside the readout rather than beside the Run button on purpose: it
 * is true of *this* fan and nothing else, and a fan is cleared the moment either
 * handle moves. A panel that outlived its run would go on describing σs the
 * course picker had already changed — the same staleness the button exists to
 * avoid, reintroduced one element away.
 *
 * The mix leads when there is one, because a derived figure with no stated
 * provenance is the thing a reader cannot check. Without one the σ came off
 * RiskProfile's interpolated curve, and saying so is better than letting an
 * unattributed number look measured.
 *
 * Inflation is named because it is the one source of randomness deliberately
 * *not* modeled, and a reader looking at a probability is entitled to know
 * which uncertainties are in it.
 */
function assumptions(payload) {
    const p = document.createElement('p');
    p.className = 'form-text mb-0 fst-italic';
    p.title = payload.assumptions_source ?? '';

    const parts = [];

    if (payload.mix) {
        parts.push(payload.drawdown_mix && payload.drawdown_mix !== payload.mix
            ? `Drawn from a ${payload.mix} stocks/bonds/cash mix, moving to ${payload.drawdown_mix} at retirement.`
            : `Drawn from a ${payload.mix} stocks/bonds/cash mix.`);
    } else {
        parts.push('No mix stated, so the ups and downs are estimated from the return you expect.');
    }

    parts.push('Inflation is treated as steady rather than random.');

    if (payload.assumptions_as_of) {
        parts.push(`Asset-class figures reviewed ${payload.assumptions_as_of}.`);
    }

    p.textContent = parts.join(' ');

    return p;
}

function error(err) {
    const p = document.createElement('p');
    p.className = 'text-danger mb-0';
    p.textContent = err?.message || 'Could not run the simulation.';

    return p;
}

export function initRetirementSimulation(fetchRun) {
    return createRetirementSimulation({
        picker: document.getElementById('simulationCourse'),
        button: document.getElementById('runSimulation'),
        readout: document.getElementById('simulationReadout'),
    }, fetchRun);
}
