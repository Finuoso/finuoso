{{--
    The scenario's headline numbers and the coverage chart.

    Included by the Overview tab alone, directly under _scenario-header, because
    summarizing is that tab's whole job. It used to ride along at the foot of the
    other two as well; they are for editing, and you flip back here to see what an
    edit did rather than scrolling past it on every screen.

    It renders inside @section('content'), which the layout emits before
    @stack('scripts') — so #coverageChart is always in the DOM before drawChart()
    goes looking for it.

    The $projection guard lives here rather than at the call site because the
    Overview is reachable with no scenario at all.
--}}
@if ($projection)
    @php($summary = $projection['summary'])

    <div class="card mb-4 scroll-anchor" id="outlook">
        <div class="card-header">Outlook</div>
        <div class="card-body">
            @include('insurance.partials._outlook-stats', ['summary' => $summary])
        </div>
    </div>

    <div class="card mb-4">
        <div class="card-header d-flex flex-wrap justify-content-between align-items-center gap-2">
            <span>Coverage vs. Need</span>
            <span id="coverageChartLegend"></span>
        </div>
        <div class="card-body">
            <div id="coverageChart" class="insurance-chart viz-chart"
                 aria-label="Insurance needed year by year, and the coverage each policy plan would provide against it. The needs analysis page carries the same values as a table."></div>
        </div>
    </div>
@endif
