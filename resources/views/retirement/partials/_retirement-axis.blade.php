{{--
    The retirement balance axis: the legend, the SVG curve, the vertical spend
    slider beside it, and the contribution slider with its funding bands below.

    Ids and nothing else — resources/js/retirement-chart.js finds them and is
    generic over the `curve` payload. One instance per page, which is what keeps
    document-wide ids safe.

    min/max/value on both ranges are server-rendered so each handle is in the
    right place before the module runs — the no-flash half of the view-preference
    rule, applied to an analysis input.

    The spend slider sits to the *right of the plot* and measures dollars a
    month, while the y axis measures a total balance. Same unit, wildly
    different scale, so it is separated by a gutter and carries its own tick
    labels: without both, a control abutting the axis reads as part of it.
    Below the module's own NARROW breakpoint it becomes an ordinary horizontal
    slider under the chart, where there is no room for the arrangement and no
    axis for it to be confused with.

    The funding bands live on the *contribution slider's own track*, not on the
    plot: the debt chart's x axis is the payment, so payment-curve.js draws its
    zones as rects across the plot area, while this chart's x axis is time and
    the contribution is a control beside it. Every horizontal position below is
    therefore inset by half a thumb — a range handle's center travels from half
    a thumb in to half a thumb short of the far edge, never 0% to 100%, and a
    boundary at a naive p% would sit beside the handle it describes rather than
    under it.

    The php directive below is the *block* form throughout (written without its
    @ here, and everywhere else in this file's prose: Blade compiles directives
    before it strips comments, so naming one opens it for real and swallows the
    page down to the next terminator). Blade's block regex runs from the first
    inline form to that terminator, so the two forms cannot be mixed in one
    file — and block is what this needs, because the gradient's `calc(...)`
    strings are not parenthesis-balanced and the inline form counts brackets
    without knowing it is looking at a string literal.

    Expects: $curve (the RetirementAxis payload).
--}}
@php
    $spend = $curve['spend'];
    $span = max(0.01, $spend['top'] - $spend['floor']);

    // The two tracking marks -- and the danger zones that grow out of them --
    // have to be in the DOM whether or not the server has a figure for them.
    // retirement-chart.js recomputes both from the *opposing* handle on every
    // drag, so an element that was never rendered can never be brought back
    // on-scale: a required contribution of $0 at page load (you already
    // contribute enough) could otherwise never reappear when the spend handle
    // goes up. The payload's own guards still decide the opening state; from
    // then on the browser owns visibility.
    $trackingLabels = ['required' => 'Min to support spend', 'sustainable' => 'Max funding supports'];

    $withTracking = function (array $markers, string $key) use ($trackingLabels): array {
        foreach ($markers as $marker) {
            if ($marker['key'] === $key) {
                return $markers;
            }
        }

        return [...$markers, [
            'key' => $key,
            'payment' => 0.0,
            'label' => $trackingLabels[$key],
            'hidden' => true,
        ]];
    };

    $spendMarks = $withTracking($spend['markers'], 'sustainable');

    $contribution = $curve['contribution'];
    $contributionSpan = max(0.01, $contribution['top'] - $contribution['floor']);
    $zones = $contribution['zones'];

    // Where a dollar figure sits along the handle's travel, 0..1.
    $at = fn ($amount) => min(1, max(0, ($amount - $contribution['floor']) / $contributionSpan));

    // ...and the same fraction as a gradient stop on the full-width track. The
    // interior boundaries are inset; the two ends are pinned to 0/100% so the
    // half-thumb cap at each end takes its neighbor's color rather than
    // falling back to the bare groove.
    $stop = fn ($amount) => 'calc(var(--range-thumb) / 2 + (100% - var(--range-thumb)) * '
        .round($at($amount), 4).')';

    $last = count($zones) - 1;

    $trackGradient = $zones === [] ? null : 'linear-gradient(to right, '.implode(', ', array_map(
        fn ($zone, $i) => 'var(--band-track-'.$zone['tier'].') '
            .($i === 0 ? '0' : $stop($zone['from'])).' '
            .($i === $last ? '100%' : $stop($zone['to'])),
        $zones,
        array_keys($zones),
    )).')';

    // The tier the handle opens in, server-rendered so the chip does not flash
    // in after the module runs. retirement-chart.js owns it from then on.
    $openTier = $zones === [] ? null : ($contribution['tiers'][$contribution['selected']] ?? null);
    // updateTierChip()'s own test, at the position the handle opens on.
    $openAt = $contribution['points'][$contribution['selected']] ?? 0;
    $openUnbudgeted = $contribution['unbudgeted_to'] !== null
        && $openAt > 0 && $openAt <= $contribution['unbudgeted_to'] + 0.005;

    // Positions resolved here rather than in the loop, so the whole file keeps
    // to the block form (see the note above).
    //
    // Sorted by position and *then* striped across two rows, so the opening
    // stagger alternates in the order the reader sees rather than in payload
    // order — two marks next to each other on the track would otherwise share a
    // row whenever their payload indices happened to have the same parity.
    // This is only the pre-paint guess: retirement-chart.js repacks the rows
    // once it can measure the labels, which is the only way to know whether two
    // of them actually overlap at this width.
    $marks = collect($withTracking($contribution['markers'], 'required'))
        ->map(fn (array $marker) => $marker + ['position' => round(100 * $at($marker['payment']), 2)])
        ->sortBy('position')
        ->values()
        ->map(fn (array $mark, int $i) => $mark + ['row' => $i % 2])
        ->all();

    // How much of the axis to draw. Retired has only one span worth drawing —
    // there are no saving years left — so the control is not offered there.
    $chartSpan = \App\Support\ViewPreference::get('retirement.chart_span');
    $offerSpan = $curve['stage'] !== \App\Enums\LifeStage::Retired->value;
@endphp

{{-- Was a hand-written alert covering only the blind case. The four states and
     their copy live on App\Enums\FundingGap, which now carries a second set of
     sentences for this axis, so the two surfaces cannot drift and the two
     non-blind states — linked to an unbudgeted line, and nothing linked at all —
     are no longer silent. Renders nothing when a linked line carries a budget. --}}
<x-funding-gap :gap="$capacity?->fundingGap()" :year="$contribution['capacity']['year']"
               :surface="\App\Enums\FundingSurface::Contribution" />

{{-- The legend shares its row with the span picker, which zooms the drawing
     only: every figure on the page still reads the whole horizon. The picker
     saves through view-prefs.js and retirement-chart.js redraws on the same
     change event, with draw() rather than apply(), so a Monte Carlo fan
     survives it. See the stage rule in docs/retirement-rules.md. --}}
<div class="d-flex flex-wrap align-items-center justify-content-between gap-2 mb-2">
    <div id="retirementChartLegend" class="viz-legend"></div>
    @if ($offerSpan)
        <div class="d-flex align-items-center gap-2">
            <label class="form-label small mb-0 text-nowrap" for="retirementChartSpan">Show</label>
            <select class="form-select form-select-sm w-auto" id="retirementChartSpan"
                    data-view-pref="retirement.chart_span">
                @foreach (\App\Enums\RetirementChartSpan::cases() as $option)
                    <option value="{{ $option->value }}" @selected($chartSpan === $option)>{{ $option->label() }}</option>
                @endforeach
            </select>
        </div>
    @endif
</div>

<div class="retirement-axis">
    <div class="retirement-axis-plot">
        <div id="retirementChart" class="viz-chart retirement-chart"></div>
        {{-- What each line and marker is, filled by retirement-chart.js only
             where the chart is too narrow to name them on the drawing. --}}
        <div id="retirementChartKey" class="viz-legend retirement-chart-key" hidden></div>
    </div>

    <div class="retirement-axis-spend">
        {{-- The unit, said out loud. Nothing on this page named it for a long
             time, which is how a marker in retirement-year dollars came to sit
             on a today's-dollars axis unnoticed — and how the handle came to
             default to it. The grown figure keeps its place underneath as a
             statement about the plan rather than as a position on the axis;
             retirement-chart.js writes it from the payload's inflation_factor. --}}
        <label class="form-label fw-bold small mb-1 text-center" for="spendSlider">
            Spend: <span id="spendValue"><x-money :amount="$spend['current']" /></span>/mo
            <span class="d-block fw-normal retirement-spend-unit">in today's money</span>
            <span class="d-block fw-normal retirement-spend-future" id="spendFutureValue">
                &asymp; <x-money :amount="$spend['current'] * $spend['inflation_factor']" />/mo by {{ $curve['retirement_year'] }}
            </span>
        </label>
        <div class="retirement-spend-track">
            <input type="range" class="form-range retirement-spend-slider" id="spendSlider"
                   min="{{ $spend['floor'] }}" max="{{ $spend['top'] }}" step="1"
                   value="{{ $spend['current'] }}"
                   aria-describedby="retirementReadout">
            <div class="retirement-spend-scale" aria-hidden="true">
                {{-- Everything above the "makes the money last" line: spend
                     more than that and the pot runs dry before the plan ends.
                     First child so the marks paint over it. Its bottom edge and
                     that line are written from one percentage in one call, so
                     the shading and the boundary cannot drift apart. --}}
                <span class="retirement-spend-danger" data-zone="sustainable" hidden></span>

                @foreach ($spendMarks as $marker)
                    {{-- Keyed so retirement-chart.js can find the one it moves:
                         "Makes the money last" is a function of the contribution
                         handle, so it tracks that handle rather than standing
                         still and going quietly wrong. --}}
                    <span class="retirement-spend-mark" data-mark="{{ $marker['key'] }}"
                          @if ($marker['hidden'] ?? false) hidden @endif
                          style="bottom: {{ round(100 * ($marker['payment'] - $spend['floor']) / $span, 2) }}%">
                        <span class="retirement-spend-mark-label">{{ $marker['label'] }} <x-money :amount="$marker['payment']" />/mo</span>
                    </span>
                @endforeach
            </div>
        </div>

        {{-- The worksheet sits with the handle it fills, not up in the form's
             button row where it used to live: the slider is the fast way to
             answer what retirement costs and this is the way to answer it well,
             and the two reading as one control is the point.

             The tag is shown by retirement-spend.js the moment "Use this
             figure" is pressed, and hidden again by Reset. It is deliberately
             *not* driven by the spend differing from what is stored: dragging
             a handle plainly moves it, while a modal with a submit button in it
             feels like a save and is not one — that gap is the whole thing this
             tag exists to close. --}}
        <div class="retirement-spend-actions">
            <button type="button" class="btn btn-sm btn-link p-0" data-bs-toggle="modal" data-bs-target="#spendModal">
                Work it out from my spending
            </button>
            <span class="badge text-bg-warning mt-1" data-model-estimate-tag hidden>Not saved yet</span>
        </div>
    </div>
</div>

{{-- Where a simulation run says what it found. Directly under the plot, because
     the fan it describes is drawn there and the button that asked for it is in
     the card header — putting the sentence at the foot of the card left the
     answer half a screen from the question. Server-rendered empty and filled by
     retirement-simulation.js: there is nothing to say until the reader asks, and
     once they move a handle there is nothing true to say, so it empties rather
     than going stale. aria-live because a button press deserves an answer that
     is announced; polite rather than assertive, since the run takes a second and
     nothing else is waiting on it. --}}
<div id="simulationReadout" class="mt-2" aria-live="polite" hidden></div>

<label class="form-label fw-bold mt-3 mb-1" for="contributionSlider">
    Monthly contribution: <span id="contributionValue"><x-money :amount="$contribution['current']" /></span>/mo
    {{-- What is funding the level under the handle. Color is never the only
         carrier, and the band directly under a handle is hardest to read at
         exactly the moment the handle is covering it. --}}
    <span class="payment-band-chip ms-1" data-contribution-tier
          @if ($openTier) data-tier="{{ $openTier }}" @else hidden @endif>{{
        $openTier ? ($openUnbudgeted ? 'Not in your budget' : $contribution['tier_labels'][$openTier] ?? $openTier) : ''
    }}</span>
</label>

<div class="retirement-contribution-track" style="--mark-rows: {{ min(2, count($marks)) }}">
    <input type="range" class="form-range retirement-contribution-slider" id="contributionSlider"
           min="{{ $contribution['floor'] }}" max="{{ $contribution['top'] }}" step="1"
           value="{{ $contribution['current'] }}"
           @if ($trackGradient) style="--contribution-track: {{ $trackGradient }}" @endif
           aria-describedby="retirementReadout">

    {{-- The markers the payload already carries: what you contribute now, what
         your budget covers, what makes the money last, and each strategy's
         suggestion. Labels alternate between two rows because four of them do
         not fit on one at any plausible width — the stagger the chart's own
         retirement markers use. aria-hidden: the slider announces its value
         through aria-valuetext and the readout says the rest. --}}
    <div class="retirement-contribution-scale" aria-hidden="true">
        {{-- The mirror image of the spend zone: here it is everything *below*
             the line that leaves the pot short, so it grows from the left. --}}
        <span class="retirement-contribution-danger" data-zone="required" hidden></span>

        @foreach ($marks as $mark)
            <span @class([
                      'retirement-contribution-mark',
                      'is-row1' => $mark['row'],
                      'is-start' => $mark['position'] < 12,
                      'is-end' => $mark['position'] > 88,
                  ])
                  data-mark="{{ $mark['key'] }}"
                  @if ($mark['hidden'] ?? false) hidden @endif
                  style="left: {{ $mark['position'] }}%">
                {{-- No break before /mo: the label is measured to decide
                     whether it fits, so a newline's collapsed space is width
                     spent on nothing. --}}
                <span class="retirement-contribution-mark-label">{{ $mark['label'] }} <x-money :amount="$mark['payment']" />/mo</span>
            </span>
        @endforeach
    </div>
</div>

<div id="retirementChartBands" class="payment-curve-bands retirement-axis-bands small mt-1"></div>

{{-- The employer match left on the table at the handle's position: each
     match is its rate times the contribution, up to its cap, so below the
     "Full employer match" mark part of it is not paid. retirement-chart.js
     rewrites it on every move from the payload's match terms. --}}
@php($matchTerms = $contribution['match']['terms'] ?? [])
@php($unclaimedAtOpen = collect($matchTerms)->sum(fn ($t) => max(0, $t['cap'] - $t['slope'] * $contribution['current'])))
<p class="form-text mt-1 mb-0" data-match-unclaimed @if ($unclaimedAtOpen < 0.005) hidden @endif>
    Leaves <strong data-match-unclaimed-amount><x-money :amount="$unclaimedAtOpen" :precision="0" />/mo</strong> of
    employer match unclaimed: the full match starts at
    <x-money :amount="$contribution['match']['threshold'] ?? 0" :precision="0" />/mo.
</p>

{{-- The dark band, stated in words. It renders on every branch once anything is
     linked, never only when there is room left: "you budget more than you put
     in" and "you put in more than you budget" are the two halves of one fact,
     and a line that appears only for the flattering half is a line the reader
     cannot trust. The shape the Debts tab's budget-adoption rule already uses. --}}
@if ($reconciliation)
    @php($lines = count($reconciliation['categories']))
    <p class="form-text mt-1 mb-0">
        You budget <strong><x-money :amount="$reconciliation['budgeted']" />/mo</strong>
        across {{ $lines }} {{ Str::plural('category', $lines) }} funding these accounts, and put in
        <strong><x-money :amount="$reconciliation['contributions']" /></strong>.
        @if ($reconciliation['shortfall'] > 0)
            <span class="text-warning-emphasis">That is
                <x-money :amount="$reconciliation['shortfall']" />/mo more than the budget carries</span>
            — the difference is coming out of income your budget assigns to nothing, which is the
            pale band above rather than the dark one.
        @elseif ($reconciliation['surplus'] > 0)
            <span class="text-success"><x-money :amount="$reconciliation['surplus']" />/mo of
                that budget is not yet going in.</span>
        @else
            That is exactly what you budget for it.
        @endif
    </p>
@endif

<p id="retirementReadout" class="mt-2 mb-0" aria-live="polite">
    Paying in <x-money :amount="$contribution['current']" /> a month and spending
    <x-money :amount="$spend['current']" /> a month.
</p>

