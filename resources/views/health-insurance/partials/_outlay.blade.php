{{-- The same plan year repeated, with what is left in the HSA invested: the
     one place the HSA's growth is counted (the HSA and outlay rules in
     docs/health-insurance-rules.md). Shown only when some plan carries an
     HSA — without one every line is straight and says nothing the table
     above does not. health-charts.js fills the table from the same figures. --}}
@if ($outlay && $outlay->hasHsa())
    <div class="card mb-4">
        <div class="card-header d-flex flex-wrap justify-content-between align-items-center gap-2">
            <span>Over the years, with the HSA invested</span>
            <span class="d-flex flex-wrap align-items-center gap-2">
                <label class="visually-hidden" for="healthOutlayLevel">Level of care each year</label>
                <select class="form-select form-select-sm w-auto" id="healthOutlayLevel">
                    @foreach (\App\Enums\HealthUsageLevel::cases() as $level)
                        <option value="{{ $level->value }}" @selected($level === \App\Enums\HealthUsageLevel::Medium)>{{ $level->label() }} care every year</option>
                    @endforeach
                </select>
                <label class="visually-hidden" for="healthOutlayYears">How many years</label>
                <select class="form-select form-select-sm w-auto" id="healthOutlayYears">
                    @foreach ([5, 10, 20, 30] as $years)
                        <option value="{{ $years }}" @selected($years === 20)>{{ $years }} years</option>
                    @endforeach
                </select>
            </span>
        </div>
        <div class="card-body">
            <div id="healthOutlayLegend" class="mb-2"></div>
            <div id="healthOutlayChart" class="insurance-chart viz-chart"
                 data-outlay="{{ json_encode($outlay->toArray()) }}"></div>
            <div class="table-responsive mt-3">
                <table class="table table-sm mb-0" data-outlay-table>
                    <thead>
                        <tr>
                            <th scope="col">Plan</th>
                            <th scope="col" class="text-end" data-outlay-through>Cost</th>
                            <th scope="col" class="text-end" data-outlay-balance>HSA balance</th>
                        </tr>
                    </thead>
                    <tbody></tbody>
                </table>
            </div>
            <p class="small text-muted mt-2 mb-0">
                What each plan has cost by each year if {{ $comparison->plan_year }} repeated &mdash; the same premiums and the same
                care &mdash; counting what the HSA has earned. Each year's leftover goes in at the year's end and is assumed to earn
                {{ rtrim(rtrim(number_format($outlay->ratePct, 2), '0'), '.') }}% a year,
                @if ($outlay->mixStated)
                    what its {{ $outlay->mix }} stocks/bonds/cash mix is expected to return.
                @else
                    the cash rate, since nothing says how it is invested.
                @endif
                Set the mix under <strong>Settings</strong>. Money a cheaper plan saves you could be invested too; only the HSA's
                growth is counted here.
            </p>
        </div>
    </div>
@endif
