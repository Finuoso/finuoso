@php($projection = $data['projection'])
@if ($projection && ! $projection['outlook']->funded)
    @include('dashboard.widgets._empty', [
        'message' => 'Nothing saved for retirement yet.',
        'action' => 'Go to retirement accounts',
        'href' => route('retirement.accounts'),
    ])
@elseif ($projection)
    @php($tone = $projection['status'] === 'on_track' ? 'text-success' : ($projection['status'] === 'at_risk' ? 'text-warning' : 'text-danger'))
    <div class="card-body widget-body text-center">
        <div class="widget-lead">
            <div class="widget-hero {{ $tone }}">
                {{ $projection['health_score'] !== null ? $projection['health_score'].'%' : '—' }}
            </div>
            <p class="fw-semibold mb-1 {{ $tone }}">
                {{ ['on_track' => 'On track', 'at_risk' => 'At risk', 'off_track' => 'Off track', 'unknown' => 'Unknown'][$projection['status']] }}
            </p>
            {{-- The projection and what it is measured against, on a line of
                 their own beneath the status rather than run on after it: as
                 one sentence it wrapped two or three times in a narrow widget. --}}
            <p class="widget-caption">
                @if ($projection['required_pot'] === null)
                    <x-fit>
                        Projected <x-money :amount="$projection['projected_total']" :precision="0" />
                        @if ($projection['target_amount'] !== null)
                            of <x-money :amount="$projection['target_amount']" :precision="0" /> needed
                        @endif
                        <x-slot:compact>
                            Projected <x-money :amount="$projection['projected_total']" :precision="0" />
                            @if ($projection['target_amount'] !== null)
                                of <x-money :amount="$projection['target_amount']" :precision="0" />
                            @endif
                        </x-slot:compact>
                    </x-fit>
                @elseif ($projection['has_own_target'])
                    Projected <x-money :amount="$projection['projected_total']" :precision="0" /><br>
                    <x-fit>
                        your target <x-money :amount="$projection['target_amount']" :precision="0" />
                        <x-slot:compact>target <x-money :amount="$projection['target_amount']" :precision="0" /></x-slot:compact>
                    </x-fit>
                    @if ($projection['target_amount'] < $projection['required_pot'])
                        &middot; <span class="text-warning">needs <x-money :amount="$projection['required_pot']" :precision="0" /></span>
                    @endif
                @else
                    <x-fit>
                        Projected <x-money :amount="$projection['projected_total']" :precision="0" />
                        of <x-money :amount="$projection['required_pot']" :precision="0" /> needed
                        <x-slot:compact>
                            Projected <x-money :amount="$projection['projected_total']" :precision="0" />
                            of <x-money :amount="$projection['required_pot']" :precision="0" />
                        </x-slot:compact>
                    </x-fit>
                @endif
            </p>
        </div>
        {{-- The one line worth carrying onto the dashboard, because it is the
             finding nobody goes looking for. The score above already reflects
             it — a depleting plan can never read on track — but a year and an
             age are what make anyone open the planner. --}}
        @if ($projection['depleted_year'] !== null)
            <p class="text-danger mb-0 small">Money runs out in&nbsp;{{ $projection['depleted_year'] }}</p>
        @endif
        @php($until = intdiv($projection['months_to_retirement'], 12).'y '.($projection['months_to_retirement'] % 12).'m')
        <p class="text-muted small mb-0 mt-1">
            <x-fit>
                {{ str_replace(' ', "\u{00A0}", $until) }} until retirement
                <x-slot:compact>Retire in {{ str_replace(' ', "\u{00A0}", $until) }}</x-slot:compact>
            </x-fit>
        </p>
    </div>
    <div class="card-footer text-end">
        <a href="{{ route('retirement.index') }}">Full planner &raquo;</a>
    </div>
@else
    @include('dashboard.widgets._empty', [
        'message' => 'Retirement planner not set up yet.',
        'action' => 'Set up retirement planner',
        'href' => route('retirement.index'),
    ])
@endif
