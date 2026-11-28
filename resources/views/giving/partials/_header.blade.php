{{--
    The giving tool's header: the year, switched by plain links (not the budget's
    year component, which carries Manage Budgets and the planner's own script),
    then the three tabs. The tabs are one surface, declared once here, the
    insurance tools' arrangement. Each is a real route for the year on screen.
--}}
@php($tabs = [
    ['route' => 'giving.index', 'label' => 'Overview'],
    ['route' => 'giving.amount', 'label' => 'How much'],
    ['route' => 'giving.causes', 'label' => 'Causes'],
])
@php($current = request()->route()?->getName() ?? 'giving.index')

<div class="text-center page-header">
    <div class="row align-items-center justify-content-center g-2">
        <div class="col-auto">
            <a class="btn btn-outline-primary year-nav-arrow" href="{{ route($current, $year - 1) }}"
               aria-label="Previous year ({{ $year - 1 }})" title="{{ $year - 1 }}">&laquo;</a>
        </div>
        <div class="col-auto">
            <h1 class="mb-0">
                Giving
                <span class="dropdown">
                    <a class="text-decoration-none fw-bold dropdown-toggle" href="#" role="button"
                       data-bs-toggle="dropdown" aria-expanded="false" aria-label="Choose a year">{{ $year }}</a>
                    <ul class="dropdown-menu dropdown-menu-end text-start">
                        @foreach ($years as $option)
                            <li><a class="dropdown-item {{ $option == $year ? 'active' : '' }}"
                                   href="{{ route($current, $option) }}">{{ $option }}</a></li>
                        @endforeach
                    </ul>
                </span>
            </h1>
        </div>
        <div class="col-auto">
            @if ($year + 1 <= \App\Support\YearParam::max())
                <a class="btn btn-outline-primary year-nav-arrow" href="{{ route($current, $year + 1) }}"
                   aria-label="Next year ({{ $year + 1 }})" title="{{ $year + 1 }}">&raquo;</a>
            @else
                <button type="button" class="btn btn-outline-primary year-nav-arrow" disabled
                        aria-label="Next year ({{ $year + 1 }})">&raquo;</button>
            @endif
        </div>
    </div>
    <p class="lead mb-0">Decide how much to give, then split it across the causes you support.
        <x-help-link key="giving" label="How the giving tool works" class="small" /></p>
</div>

<ul class="nav nav-tabs tab-strip mt-3 mb-4">
    @foreach ($tabs as $tab)
        @php($isCurrent = request()->routeIs($tab['route']))
        <li class="nav-item">
            <a @class(['nav-link', 'active' => $isCurrent]) href="{{ route($tab['route'], $year) }}"
               @if ($isCurrent) aria-current="page" @endif>{{ $tab['label'] }}</a>
        </li>
    @endforeach
</ul>
