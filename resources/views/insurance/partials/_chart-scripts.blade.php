{{--
    Included *inside* the Overview's single script type="module" block, not as its own
    block: module scope is per-script.

    The Overview is the only tab carrying the chart, so it is the only one that
    includes this.
--}}
// Coverage-vs-need chart. Slot 1 is always the need; each plan keeps the slot the
// server assigned it, so a plan is the same color in the chart, the Overview's
// coverage table and the legend. A plan holding no policies on this scenario's
// insured has no slot and so no series — it is still listed, at zero, because the
// active plan has to be visible somewhere; it just has nothing to plot. Plans past
// slot 8 have no series either (see the palette note in app.scss).
const chartEl = document.getElementById('coverageChart');
function drawChart(p) {
    if (!chartEl) return;
    renderInsuranceChart(chartEl, {
        years: p.years,
        legend: document.getElementById('coverageChartLegend'),
        series: [
            { label: 'Insurance needed', slot: 1, values: p.insurance_needed, area: true },
            ...p.plans
                .filter((plan) => plan.slot !== null)
                .map((plan) => ({
                    label: plan.active ? `${plan.name} (active)` : plan.name,
                    slot: plan.slot,
                    values: plan.coverage,
                    step: true,
                })),
        ],
    });
}

{{-- Only what the chart plots. The full projection carries every line item,
     override source and cell note, which is a lot of payload for a few lines —
     and the slotless plans carry a zeros-array each, so they are dropped here
     rather than shipped and filtered in the browser. --}}
@if ($projection)
@php($chartPayload = [
    'years' => $projection['years'],
    'insurance_needed' => $projection['insurance_needed'],
    'plans' => array_values(array_map(
        fn ($plan) => Illuminate\Support\Arr::only($plan, ['name', 'slot', 'active', 'coverage']),
        array_filter($projection['plans'], fn ($plan) => $plan['slot'] !== null),
    )),
])
drawChart(@js($chartPayload));
@endif
