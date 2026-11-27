// The Monte Carlo run's button, picker and readout.
//
// This module is where the "a fan belongs to the figures it was run at" rule is
// actually enforced, and none of that enforcement is visible to the PHP suite —
// it renders the Blade and never runs a line of this. The invalidation rules
// below are the whole reason the feature is honest rather than merely pretty: a
// fan left on screen after a handle moves is an answer to a question nobody
// asked, drawn in the same ink as the answer to the one they did.

import { afterEach, beforeEach, describe, expect, test, vi } from 'vitest';
import { createRetirementSimulation } from './retirement-simulation';

beforeEach(() => {
    document.body.innerHTML = `
        <select id="simulationCourse">
            <option value="current">Current course</option>
            <option value="strategy-1">Steady</option>
        </select>
        <button id="runSimulation" data-label-idle="Run simulation" data-label-stale="Run again">
            Run simulation
        </button>
        <div id="simulationReadout" hidden></div>`;
});

afterEach(() => {
    document.body.innerHTML = '';
    vi.restoreAllMocks();
});

const els = () => ({
    picker: document.getElementById('simulationCourse'),
    button: document.getElementById('runSimulation'),
    readout: document.getElementById('simulationReadout'),
});

const payload = (overrides = {}) => ({
    course: 'current',
    label: 'Current course',
    slot: 1,
    contribution: 1200,
    spend: 5000,
    volatility_pct: 10,
    drawdown_volatility_pct: 10,
    mix: null,
    drawdown_mix: null,
    assumptions_as_of: '2026-08',
    assumptions_source: 'Long-run asset-class averages.',
    final_age: 92,
    p10: [0, 100],
    p50: [0, 500],
    p90: [0, 900],
    success_rate: 0.843,
    trials: 1000,
    median_depletion_year: null,
    early_depletion_year: 2081,
    ...overrides,
});

/** Put the module at a known handle position, the way the chart's apply() does. */
function settle(contribution = 1200, spend = 5000) {
    document.dispatchEvent(new CustomEvent('retirement:change', {
        detail: { contribution, spend },
    }));
}

const button = () => document.getElementById('runSimulation');
const readout = () => document.getElementById('simulationReadout');

/** The fan the chart would have received, or null. */
function watchFan() {
    const seen = [];
    document.addEventListener('retirement:simulation', (e) => seen.push(e.detail));

    return seen;
}

describe('running a simulation', () => {
    test('asks for the course and the figures the handles are on', async () => {
        const fetchRun = vi.fn().mockResolvedValue(payload());
        const sim = createRetirementSimulation(els(), fetchRun);

        settle(1200, 5000);
        await sim.run();

        expect(fetchRun).toHaveBeenCalledWith({
            course: 'current',
            monthly_contribution: 1200,
            retirement_spend_monthly: 5000,
        });
    });

    test('hands the chart the three percentile arrays', async () => {
        const fan = watchFan();
        const sim = createRetirementSimulation(els(), vi.fn().mockResolvedValue(payload()));

        settle();
        await sim.run();

        expect(fan.at(-1)).toEqual({
            course: 'current',
            p10: [0, 100],
            p50: [0, 500],
            p90: [0, 900],
        });
    });

    test('leads with the success rate, in whole futures rather than a percentage of nothing', async () => {
        const sim = createRetirementSimulation(els(), vi.fn().mockResolvedValue(payload()));

        settle();
        await sim.run();

        expect(readout().hidden).toBe(false);
        expect(readout().textContent).toContain('Current course —');
        expect(readout().textContent).toContain('84%');
        expect(readout().textContent).toContain('1,000 simulated futures');
        expect(readout().textContent).toContain('age 92');
    });

    /**
     * Two depletion years that descend (typical 2075, worst tenth 2064) read as
     * a mistake in a comma-joined list and as plain fact in two sentences.
     */
    test('states the depletion years as their own sentences', () => {
        const sim = createRetirementSimulation(els(), vi.fn().mockResolvedValue(payload({
            median_depletion_year: 2075,
            early_depletion_year: 2064,
        })));

        settle();

        return sim.run().then(() => {
            expect(readout().textContent).toContain('The typical future ran out in 2075.');
            expect(readout().textContent).toContain('In the worst tenth it was gone by 2064.');
        });
    });

    test('says nothing about running out when nothing ran out', async () => {
        const sim = createRetirementSimulation(els(), vi.fn().mockResolvedValue(payload({
            success_rate: 1,
            median_depletion_year: null,
            early_depletion_year: null,
        })));

        settle();
        await sim.run();

        expect(readout().textContent).not.toContain('ran out');
        expect(readout().textContent).not.toContain('gone by');
    });

    // The natural misreading of a fan chart is that its edges are paths. They
    // are not, and the copy has to say so.
    test('says the shading is per-year rather than a pair of futures', async () => {
        const sim = createRetirementSimulation(els(), vi.fn().mockResolvedValue(payload()));

        settle();
        await sim.run();

        expect(readout().textContent).toContain('in each year');
    });

    test('reports a failure in the readout rather than throwing', async () => {
        const sim = createRetirementSimulation(
            els(),
            vi.fn().mockRejectedValue(new Error('Something broke.')),
        );

        settle();
        await sim.run();

        expect(readout().textContent).toContain('Something broke.');
        expect(button().disabled).toBe(false);
    });

    test('disables the button while a run is in flight', async () => {
        let release;
        const pending = new Promise((resolve) => { release = resolve; });
        const sim = createRetirementSimulation(els(), vi.fn().mockReturnValue(pending));

        settle();
        const running = sim.run();

        expect(button().disabled).toBe(true);
        expect(button().textContent).toContain('Simulating');

        release(payload());
        await running;

        expect(button().disabled).toBe(false);
    });
});

// What the run took as given. It lives inside the readout rather than beside the
// Run button because it is true of *this* fan and nothing else — a panel that
// outlived its run would go on describing σs the course picker had changed.
describe('the assumptions line', () => {
    test('names the mix both σs were read off', async () => {
        const sim = createRetirementSimulation(
            els(),
            vi.fn().mockResolvedValue(payload({ mix: '70/25/5' })),
        );

        settle();
        await sim.run();

        expect(readout().textContent).toContain('Drawn from a 70/25/5 stocks/bonds/cash mix.');
    });

    test('names both mixes when the pot moves at retirement', async () => {
        const sim = createRetirementSimulation(
            els(),
            vi.fn().mockResolvedValue(payload({ mix: '70/25/5', drawdown_mix: '30/60/10' })),
        );

        settle();
        await sim.run();

        expect(readout().textContent).toContain('moving to 30/60/10 at retirement');
    });

    // A derived number with no stated provenance is the thing a reader cannot
    // check, so the absence is said rather than left to look measured.
    test('says so when no mix was stated', async () => {
        const sim = createRetirementSimulation(els(), vi.fn().mockResolvedValue(payload()));

        settle();
        await sim.run();

        expect(readout().textContent)
            .toContain('No mix stated, so the ups and downs are estimated from the return you expect.');
    });

    // The one source of randomness deliberately left out, and the age of the
    // figures the rest of it rests on.
    test('names what is not modeled, and how old the numbers are', async () => {
        const sim = createRetirementSimulation(els(), vi.fn().mockResolvedValue(payload()));

        settle();
        await sim.run();

        expect(readout().textContent).toContain('Inflation is treated as steady rather than random.');
        expect(readout().textContent).toContain('Asset-class figures reviewed 2026-08.');
    });

    // Two σs, because they are two different numbers and only the first was ever
    // quoted — which left the drawdown half of the fan, the half a bad sequence
    // does the most damage in, looking like it came from the other.
    test('quotes the drawdown σ only when it differs', async () => {
        const same = createRetirementSimulation(els(), vi.fn().mockResolvedValue(payload()));

        settle();
        await same.run();

        expect(readout().textContent).toContain('10% a year of ups and downs');
        expect(readout().textContent).not.toContain('after you retire');

        const moved = createRetirementSimulation(
            els(),
            vi.fn().mockResolvedValue(payload({ drawdown_volatility_pct: 6.5 })),
        );

        settle();
        await moved.run();

        expect(readout().textContent).toContain('6.5% after you retire');
    });
});

describe('invalidation', () => {
    test('a moved handle clears the fan and offers a re-run', async () => {
        const fan = watchFan();
        const sim = createRetirementSimulation(els(), vi.fn().mockResolvedValue(payload()));

        settle(1200, 5000);
        await sim.run();
        expect(readout().hidden).toBe(false);

        settle(1300, 5000);

        expect(fan.at(-1)).toBeNull();
        expect(readout().hidden).toBe(true);
        expect(button().textContent).toContain('Run again');
    });

    // The chart dispatches retirement:change during its own setup, at the
    // handles' opening positions. That is how this module learns where they are
    // — it must not read it as movement, or the button would open stale.
    //
    // Asserted against this instance's own state and its own DOM rather than
    // against the event bus: `document` is shared, every instance an earlier
    // test built is still listening on it, and their clears would be counted
    // here. They write to nodes that have since been detached, so the live DOM
    // is the honest place to look.
    test('the opening position is not a change', () => {
        const sim = createRetirementSimulation(els(), vi.fn());

        settle(1200, 5000);

        expect(sim.state.contribution).toBe(1200);
        expect(sim.state.stale).toBe(false);
        expect(button().textContent).toContain('Run simulation');
    });

    test('changing the course clears the fan, since it answers a different question', async () => {
        const fan = watchFan();
        const sim = createRetirementSimulation(els(), vi.fn().mockResolvedValue(payload()));

        settle();
        await sim.run();

        const picker = document.getElementById('simulationCourse');
        picker.value = 'strategy-1';
        picker.dispatchEvent(new Event('change'));

        expect(fan.at(-1)).toBeNull();
        expect(readout().hidden).toBe(true);
    });

    test('reset clears the fan and returns the button to its idle label', async () => {
        const sim = createRetirementSimulation(els(), vi.fn().mockResolvedValue(payload()));

        settle();
        await sim.run();

        document.dispatchEvent(new CustomEvent('retirement:reset'));

        expect(readout().hidden).toBe(true);
        expect(button().textContent).toContain('Run simulation');
    });
});

describe('not asking twice', () => {
    test('dragging away and back restores the fan without a request', async () => {
        const fetchRun = vi.fn().mockResolvedValue(payload());
        const sim = createRetirementSimulation(els(), fetchRun);

        settle(1200, 5000);
        await sim.run();
        expect(fetchRun).toHaveBeenCalledTimes(1);

        settle(1300, 5000);
        settle(1200, 5000);
        await sim.run();

        expect(fetchRun).toHaveBeenCalledTimes(1);
        expect(readout().hidden).toBe(false);
    });

    test('a different course is a different question and does ask again', async () => {
        const fetchRun = vi.fn().mockResolvedValue(payload());
        const sim = createRetirementSimulation(els(), fetchRun);

        settle();
        await sim.run();

        document.getElementById('simulationCourse').value = 'strategy-1';
        await sim.run();

        expect(fetchRun).toHaveBeenCalledTimes(2);
    });

    // A slow answer for a course the reader has since moved off must not be
    // drawn. Compared rather than aborted: a stale response is harmless as long
    // as nothing renders it.
    test('a response that lands after the picker moved is dropped', async () => {
        const fan = watchFan();

        let releaseFirst;
        const first = new Promise((resolve) => { releaseFirst = resolve; });

        const fetchRun = vi.fn()
            .mockReturnValueOnce(first)
            .mockResolvedValueOnce(payload({ course: 'strategy-1', label: 'Steady' }));

        const sim = createRetirementSimulation(els(), fetchRun);

        settle();
        const stale = sim.run();

        document.getElementById('simulationCourse').value = 'strategy-1';
        await sim.run();

        releaseFirst(payload({ course: 'current' }));
        await stale;

        expect(fan.at(-1).course).toBe('strategy-1');
    });
});

test('does nothing at all on a page without the controls', () => {
    document.body.innerHTML = '';

    expect(createRetirementSimulation({
        picker: null, button: null, readout: null,
    }, vi.fn())).toBeNull();
});
