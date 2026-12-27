{{-- How the answer moves as care grows: each plan's year sampled through the
     calculator by HealthCostCurveSampler. "What changes" picks the driver —
     the household's own care (the default, every claim real), one extra bill
     on top of a year, or one need's count. Only the default is rendered; the
     page fetches the others from the curve endpoint. See the curve-drivers
     rule in docs/health-insurance-rules.md. --}}
@if ($curve !== null)
    @php
        $multiple = $comparison->members->count() > 1;
        $carers = $comparison->members->filter(fn ($member) => \App\Support\HealthCurveQuery::hasCareToWalk($comparison, $member->id));
        $hasCare = $carers->isNotEmpty();
        $onBill = $curveQuery->driver === \App\Support\HealthCurveQuery::BILL;
        $selectedBase = $onBill ? ($curveQuery->base?->value ?? '') : 'medium';
    @endphp
    <div class="card mb-4">
        <div class="card-header d-flex flex-wrap justify-content-between align-items-center gap-2">
            <span>If your care costs more, or less <x-help-link key="health-insurance-break-even" label="How this chart works" collapse="sm" class="small" /></span>
            <select class="form-select form-select-sm w-auto mw-100" id="healthCurveDriver" aria-label="What changes along the chart">
                @if ($hasCare)
                    <optgroup label="Your care">
                        <option value="care" @selected($curveQuery->driver === \App\Support\HealthCurveQuery::CARE)>{{ $multiple ? "Everyone's care" : 'Your care' }}</option>
                        @if ($multiple)
                            @foreach ($carers as $member)
                                <option value="care:{{ $member->id }}">{{ Str::ucfirst($member->possessive()) }} care</option>
                            @endforeach
                        @endif
                    </optgroup>
                @endif
                <optgroup label="Something else">
                    <option value="bill" @selected($onBill)>An extra bill</option>
                </optgroup>
                @if ($comparison->members->flatMap->needs->isNotEmpty())
                    <optgroup label="One need">
                        @foreach ($comparison->members as $member)
                            @foreach ($member->needs as $need)
                                <option value="need:{{ $need->id }}">{{ $multiple ? $member->name.' · ' : '' }}{{ $need->name }}</option>
                            @endforeach
                        @endforeach
                    </optgroup>
                @endif
            </select>
        </div>
        <div class="card-body">
            <div class="row g-2 mb-3 {{ $onBill ? '' : 'd-none' }}" id="healthCurveBill">
                <div class="col-sm-4">
                    <label class="form-label small mb-1" for="healthCurveService">Charged as</label>
                    <select class="form-select form-select-sm" id="healthCurveService">
                        <option value="">Any bill (deductible, then coinsurance)</option>
                        @foreach (\App\Support\HealthCurveQuery::BILL_SERVICES as $service)
                            <option value="{{ $service->value }}">{{ \App\Support\HealthCurveQuery::serviceLabel($service) }}</option>
                        @endforeach
                    </select>
                </div>
                <div class="col-sm-4">
                    <label class="form-label small mb-1" for="healthCurveBearer">Falls on</label>
                    <select class="form-select form-select-sm" id="healthCurveBearer" @disabled(! $multiple)>
                        <option value="">{{ $multiple ? 'Everyone, shared evenly' : $comparison->members->first()->name }}</option>
                        @if ($multiple)
                            @foreach ($comparison->members as $member)
                                <option value="{{ $member->id }}">{{ $member->name }}</option>
                            @endforeach
                        @endif
                    </select>
                </div>
                <div class="col-sm-4">
                    <label class="form-label small mb-1" for="healthCurveBase">On top of</label>
                    <select class="form-select form-select-sm" id="healthCurveBase">
                        <option value="" @selected($selectedBase === '')>No other care</option>
                        @foreach (\App\Enums\HealthUsageLevel::cases() as $level)
                            <option value="{{ $level->value }}" @selected($selectedBase === $level->value)>Your {{ $level->label() }} year</option>
                        @endforeach
                    </select>
                </div>
            </div>
            {{-- What this view holds fixed; the axis titles say what varies,
                 and the caption under the chart only reads its marks. --}}
            <p class="small text-muted mb-1" data-curve-intro @if ($curve->intro === '') hidden @endif>{{ $curve->intro }}</p>
            <p class="fw-semibold mb-2" data-curve-summary>{{ $curve->summary() }}</p>
            <div id="healthCurveLegend" class="mb-2"></div>
            <div id="healthCurveChart" class="insurance-chart viz-chart"
                 data-curve-url="{{ route('health-insurance.curve', $comparison) }}"
                 data-curve="{{ json_encode($curve->toArray()) }}"></div>
            {{-- How far the money axis reaches, and how it is laid out. Both
                 redraw in the browser from the points already held — the curve
                 endpoint is throttled, so a slider asking it again would trip
                 the limiter. Hidden on a count axis. See the reach-and-scale
                 paragraph of the curve-drivers rule. --}}
            @php
                $reaches = $curve->reaches();
                $scale = \App\Support\ViewPreference::get('health.curve_scale');
            @endphp
            <div class="row g-2 align-items-center mt-2 {{ $reaches === [] ? 'd-none' : '' }}" id="healthCurveView">
                <div class="col-sm">
                    <div class="d-flex align-items-center gap-2">
                        <label class="form-label small mb-0 text-nowrap" for="healthCurveReach">Show care up to</label>
                        <input type="range" class="form-range" id="healthCurveReach"
                               min="0" max="{{ max(0, count($reaches) - 1) }}" step="1" value="{{ max(0, count($reaches) - 1) }}"
                               aria-valuetext="Everything">
                        <output class="small text-nowrap" for="healthCurveReach" data-curve-reach>Everything</output>
                    </div>
                </div>
                <div class="col-sm-auto">
                    <div class="d-flex align-items-center gap-2">
                        <label class="form-label small mb-0" for="healthCurveScale">Scale</label>
                        <select class="form-select form-select-sm w-auto" id="healthCurveScale" data-view-pref="health.curve_scale">
                            @foreach (\App\Enums\HealthCurveScale::cases() as $option)
                                <option value="{{ $option->value }}" @selected($scale === $option)>{{ $option->label() }}</option>
                            @endforeach
                        </select>
                    </div>
                </div>
            </div>
            <p class="small text-danger mt-2 mb-0" data-curve-error hidden></p>
            <p class="small text-muted mt-2 mb-0" data-curve-caption>{{ $curve->caption }}</p>
        </div>
    </div>
@endif
