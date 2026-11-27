{{--
    The top of every life-insurance screen: the page title, the scenario switcher,
    and the tab strip that carries you between the three screens.

    Managing scenarios is deliberately not here. Edit / Remove / New used to ride
    along on all three screens, above whatever primary action the screen actually
    had; they now live on the manage screen, reached from the last item of the
    switcher — the pattern the ledger uses for Manage Accounts.

    The switcher renders even with no scenario, because that "Manage Scenarios"
    item is then the only way to create the first one.

    Its companion _scenario-summary (Outlook + the coverage chart) is included by
    the Overview alone; the other two tabs are about editing, and flip back to
    Overview to see the effect.
--}}
<x-page-header
    title="Life Insurance Planner"
    lead="Estimate how much coverage your family needs to stay financially secure" />

<div class="d-flex flex-wrap justify-content-between align-items-end gap-2 mb-3">
    <div>
        <div class="dropdown">
            <a class="h2 text-decoration-none dropdown-toggle {{ $scenario ? '' : 'text-muted' }}" href="#"
               data-bs-toggle="dropdown" aria-expanded="false">
                {{ $scenario?->name ?? 'No scenarios yet' }}
            </a>
            <ul class="dropdown-menu">
                {{-- Switching scenario keeps you on the tab you are reading. Taken
                     from the current route rather than passed in by each caller:
                     all three tab routes accept a scenario, and _tabs already
                     reads the request the same way. --}}
                @foreach ($scenarios as $option)
                    <li><a class="dropdown-item {{ $option->is($scenario) ? 'active' : '' }}"
                           href="{{ route(request()->route()->getName(), $option) }}">{{ $option->name }}</a></li>
                @endforeach
                @if ($scenarios->isNotEmpty())
                    <li><hr class="dropdown-divider"></li>
                @endif
                <li><a class="dropdown-item" href="{{ route('insurance.scenarios.index') }}">Manage Scenarios</a></li>
            </ul>
        </div>
        @if ($scenario)
            <span class="text-muted">
                @if ($scenario->insured)
                    {{ $scenario->insured->name }} &middot;
                @else
                    <span class="text-warning">No insured assigned</span> &middot;
                @endif
                {{ $scenario->start_year }}&ndash;{{ $scenario->end_year }}
            </span>
        @endif
    </div>
</div>

@include('insurance.partials._tabs')
