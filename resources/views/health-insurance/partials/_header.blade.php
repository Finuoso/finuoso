{{--
    The top of every health-insurance tab: the title, the comparison switcher
    and the tab strip — the life-insurance header, one surface over.

    Managing comparisons is deliberately not here; it lives on its own screen,
    reached from the switcher's last item (the manage-scenarios shape). The
    switcher renders even with no comparison, because that item is then the
    only way to create the first one.

    The muted line under the name states the facts every figure on the page
    rests on — who is covered, how pay arrives, the tax rates — so a reader
    looking at a surprising number can see its inputs without opening Settings.
--}}
<x-page-header
    title="Health Insurance Planner"
    lead="Compare the plans on offer against the care your household expects next year" />

<div class="d-flex flex-wrap justify-content-between align-items-end gap-2 mb-3">
    <div>
        <div class="dropdown">
            <a class="h2 text-decoration-none dropdown-toggle {{ $comparison ? '' : 'text-muted' }}" href="#"
               data-bs-toggle="dropdown" aria-expanded="false">
                {{ $comparison?->name ?? 'No comparisons yet' }}
            </a>
            <ul class="dropdown-menu">
                {{-- Switching keeps you on the tab you are reading. --}}
                @foreach ($comparisons as $option)
                    <li><a class="dropdown-item {{ $option->is($comparison) ? 'active' : '' }}"
                           href="{{ route(request()->route()->getName(), $option) }}">{{ $option->name }}</a></li>
                @endforeach
                @if ($comparisons->isNotEmpty())
                    <li><hr class="dropdown-divider"></li>
                @endif
                <li><a class="dropdown-item" href="{{ route('health-insurance.comparisons.index') }}">Manage Comparisons</a></li>
            </ul>
        </div>
        @if ($comparison)
            @include('health-insurance.partials._facts', ['comparison' => $comparison])
        @endif
    </div>
</div>

@include('health-insurance.partials._tabs')
