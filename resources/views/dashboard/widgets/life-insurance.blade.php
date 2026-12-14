@php($scenarios = $data['scenarios'])
@if ($scenarios)
    <div class="card-body widget-body">
        @php($worstGap = $scenarios->max(fn ($s) => $s['summary']['current_gap']))
        {{-- A scenario with no line items has a $0 gap only because nothing is
             entered, so it is never evidence of cover: "Fully covered" needs every
             scenario set up. --}}
        @php($unset = $scenarios->filter(fn ($s) => $s['summary']['status'] === 'no_items')->count())
        <div class="widget-lead">
            <div class="widget-hero {{ $worstGap > 0 ? 'text-danger' : ($unset > 0 ? 'text-body-secondary' : 'text-success') }}">
                @if ($worstGap > 0)
                    <x-money :amount="$worstGap" :precision="0" />
                @elseif ($unset > 0)
                    Not set up
                @else
                    Fully covered
                @endif
            </div>
            <p class="widget-caption">
                @if ($worstGap > 0)
                    Largest coverage gap across scenarios
                @elseif ($unset === $scenarios->count())
                    No scenario has any needs entered yet
                @elseif ($unset > 0)
                    Add needs to every scenario to check its cover
                @else
                    Every scenario is covered today
                @endif
            </p>
        </div>
        {{-- Most urgent first — a gap today, then cover that runs out, then
             covered, and the larger gap first within the first group — and at
             most three, so a household with many scenarios does not set the
             height of its whole dashboard row. The hero above already reads
             across every scenario, so a capped one is never the worst news
             left unsaid. --}}
        @php($ranked = $scenarios->sortBy(fn ($s) => [
            $s['summary']['current_gap'] > 0 ? 0 : ($s['summary']['status'] === 'coverage_runs_out' ? 1 : ($s['summary']['status'] === 'no_items' ? 3 : 2)),
            -$s['summary']['current_gap'],
        ])->values())
        @foreach ($ranked->take(3) as $row)
            {{-- flex-wrap + align-items-start: the badge sits beside the text
                 when there is room and drops beneath it when there is not. The
                 stock align-items: stretch is what used to draw it two lines
                 tall beside a name that wrapped. --}}
            <div class="widget-row d-flex flex-wrap align-items-start column-gap-2 small mb-2">
                <div class="widget-row-text">
                    <div class="fw-semibold text-truncate" title="{{ $row['name'] }}">{{ $row['name'] }}</div>
                    <div class="text-body-secondary">
                        needs <x-money :amount="$row['summary']['current_need']" :precision="0" />
                        @if ($row['summary']['self_insured_year'] !== null)
                            {{-- nowrap, not a no-break space: "self-insured" breaks at its own hyphen. --}}
                            &middot; <span class="text-nowrap">self-insured {{ $row['summary']['self_insured_year'] }}</span>
                        @endif
                    </div>
                </div>
                {{-- Three states, not two: a scenario whose cover meets the need
                     today and stops later used to read here as plainly "Covered",
                     which is the same blind spot the Outlook tile had. See the
                     coverage-cliff rule in docs/insurance-rules.md. --}}
                @php($runsOut = $row['summary']['status'] === 'coverage_runs_out')
                @php($noNeeds = $row['summary']['status'] === 'no_items')
                <span class="badge ms-auto {{ $row['summary']['current_gap'] > 0 ? 'text-bg-danger' : ($runsOut ? 'text-bg-warning' : ($noNeeds ? 'text-bg-secondary' : 'text-bg-success')) }}">
                    @if ($noNeeds)
                        No needs yet
                    @elseif ($row['summary']['current_gap'] > 0)
                        <x-fit>
                            Gap <x-money :amount="$row['summary']['current_gap']" :precision="0" />
                            <x-slot:compact>Gap <x-money :amount="$row['summary']['current_gap']" compact /></x-slot:compact>
                        </x-fit>
                    @elseif ($runsOut)
                        Short from {{ $row['summary']['first_gap_year'] }}
                    @else
                        Covered
                    @endif
                </span>
            </div>
        @endforeach
        @if ($ranked->count() > 3)
            <p class="small text-body-secondary mb-0">
                + {{ $ranked->count() - 3 }} more {{ Str::plural('scenario', $ranked->count() - 3) }}
            </p>
        @endif
    </div>
    <div class="card-footer text-end">
        <a href="{{ route('life-insurance.index') }}">Open planner &raquo;</a>
    </div>
@else
    @include('dashboard.widgets._empty', [
        'message' => 'No needs analysis yet.',
        'action' => 'Set up a needs analysis',
        'href' => route('life-insurance.index'),
    ])
@endif
