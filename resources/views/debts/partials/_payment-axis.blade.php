{{--
    The payment axis: the legend, the SVG curve, the funding bands, the slider
    and its readout.

    Five ids and nothing else — resources/js/payment-curve.js is generic over
    the `curve` payload and finds them by id, which is why this can serve both
    the offer analyzer and the Overview's portfolio curve without a second
    module. One instance per page, which is what keeps document-wide ids safe.

    min/max/value on the range are server-rendered so the handle is in the right
    place before the module runs — the no-flash half of the view-preference
    rule, applied to an analysis input.

    The impact row is opt-in ($impact), because it answers "what does this point
    buy me, against what I pay today" — which is the whole of the Overview's
    card and is already the analyzer's 2x2 third column. It carries the same
    stats in the same order as the Overview's current-course card (minus Total
    cost — series[0] here is always the plan-free "Current course" course, so
    its total_cost is always identical to total_interest, the same dead-weight
    reason that box is gone from that card too), so the reader compares one row
    against another rather than re-reading a sentence, and it is the *first*
    series that it describes: with plan lines drawn on the same axis, the
    question is still what paying this on the current course would do.

    Its figures are server-rendered and its deltas are not. The deltas need
    "sooner"/"less" wording that changes with the sign, and JS has to own that
    anyway since the slider rewrites it on every move — a second copy in Blade
    would be a second place for the wording to drift.

    The funding-gap notice is the x-funding-gap component (named without its
    angle brackets here, since Blade compiles component tags before it strips
    comments), and it takes only what the capacity already decided. Its four
    states, their copy, their severity and the link that closes each one live on
    App\Enums\FundingGap and are decided once by PaymentCapacity::fundingGap(),
    so this partial's two callers cannot tell the reader different things about
    the same budget — which they did, for a while, in two sentences that had
    drifted a word apart. The component is what keeps the *markup* in one place
    too, now that the Debts tab's budget card renders the same notice.

    Expects: $curve (the PaymentAxis payload), $selectedPayment, and optionally
    $impact (draw the impact row).
--}}
<x-funding-gap :gap="App\Enums\FundingGap::tryFrom($curve['capacity']['funding_gap'] ?? '')"
               :year="$curve['capacity']['year']" />

<div id="paymentCurveLegend" class="viz-legend mb-2"></div>
<div id="paymentCurve" class="viz-chart payment-curve"></div>
<div id="paymentCurveBands" class="payment-curve-bands small mt-2"></div>

{{--
    The value rides on the label only where there is no impact row to carry it —
    which is the analyzer. There the payment's live home is the 2x2's "your
    choice" column, a card-length below the handle, so without this the slider
    would have no figure beside it at all once the readout stopped naming one.
    aria-hidden because the slider already announces the same amount through its
    own aria-valuetext, and this one is updated on every move rather than
    debounced.
--}}
<label class="form-label fw-bold mt-3 mb-1" for="paymentSlider">
    Monthly payment
    @unless ($impact ?? false)
        &mdash; <span data-curve-value aria-hidden="true"><x-money :amount="$selectedPayment" /></span>
    @endunless
</label>
<input type="range" class="form-range" id="paymentSlider"
       min="{{ $curve['floor'] }}" max="{{ $curve['top'] }}" step="1"
       value="{{ $selectedPayment }}"
       aria-describedby="paymentReadout">
@if ($impact ?? false)
    @php($impactAt = $curve['series'][0]['values'][$curve['selected']] ?? null)
    <div class="row text-center g-3 mt-1" data-curve-impact>
        <div class="col-6 col-lg-4">
            <div class="text-muted small">Monthly payment</div>
            <div class="fs-4 fw-bold" data-impact="payment"><x-money :amount="$selectedPayment" /></div>
            <div class="small text-muted" data-impact-delta="payment"></div>
        </div>
        <div class="col-6 col-lg-4">
            <div class="text-muted small"><x-debt-free-label :held="$impactAt['held_balance'] ?? 0" :kept="$comparison['baseline']['leaves_loans'] ?? false" /></div>
            <div class="fs-4 fw-bold" data-impact="date">{{ $impactAt['debt_free_date'] ?? '—' }}</div>
            <div class="small text-muted" data-impact-delta="date"></div>
        </div>
        <div class="col-6 col-lg-4">
            <div class="text-muted small">Interest</div>
            <div class="fs-4 fw-bold" data-impact="interest">
                <x-money :amount="$impactAt['total_interest'] ?? 0" />
            </div>
            <div class="small text-muted" data-impact-delta="interest"></div>
        </div>
    </div>
@endif

{{--
    Empty on the server and written entirely by payment-curve.js. It used to
    open with the payment itself, which was wrong twice over: the impact row
    directly above already names that figure as its first stat, and this
    paragraph is announced *late* on purpose (ANNOUNCE_DELAY), so mid-drag the
    page printed a stale amount one line under the live one. What is left is the
    half only this sentence says — which pool pays for the payment.
--}}
<p id="paymentReadout" class="mb-0 mt-3" aria-live="polite"></p>
