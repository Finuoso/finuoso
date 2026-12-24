{{--
    The investment performance tool's header: the year, switched by plain links,
    then the three tabs, declared once here (the giving tool's arrangement).
    Each tab is a real route for the year on screen.
--}}
@php($tabs = [
    ['route' => 'investment-performance.index', 'label' => 'Overview'],
    ['route' => 'investment-performance.months', 'label' => 'Monthly figures'],
    ['route' => 'investment-performance.accounts', 'label' => 'Accounts'],
])
@php($current = request()->route()?->getName() ?? 'investment-performance.index')
@php($keep = request()->routeIs('investment-performance.months') && isset($account) && $account ? ['account' => $account->id] : [])

<div class="text-center page-header">
    <div class="row align-items-center justify-content-center g-2">
        <div class="col-auto">
            <a class="btn btn-outline-primary year-nav-arrow" href="{{ route($current, ['year' => $year - 1] + $keep) }}"
               aria-label="Previous year ({{ $year - 1 }})" title="{{ $year - 1 }}">&laquo;</a>
        </div>
        <div class="col-auto">
            <h1 class="mb-0">
                Investment Performance
                <span class="dropdown">
                    <a class="text-decoration-none fw-bold dropdown-toggle" href="#" role="button"
                       data-bs-toggle="dropdown" aria-expanded="false" aria-label="Choose a year">{{ $year }}</a>
                    <ul class="dropdown-menu dropdown-menu-end text-start">
                        @foreach ($years as $option)
                            <li><a class="dropdown-item {{ $option == $year ? 'active' : '' }}"
                                   href="{{ route($current, ['year' => $option] + $keep) }}">{{ $option }}</a></li>
                        @endforeach
                    </ul>
                </span>
            </h1>
        </div>
        <div class="col-auto">
            @if ($year + 1 <= \App\Support\YearParam::max())
                <a class="btn btn-outline-primary year-nav-arrow" href="{{ route($current, ['year' => $year + 1] + $keep) }}"
                   aria-label="Next year ({{ $year + 1 }})" title="{{ $year + 1 }}">&raquo;</a>
            @else
                <button type="button" class="btn btn-outline-primary year-nav-arrow" disabled
                        aria-label="Next year ({{ $year + 1 }})">&raquo;</button>
            @endif
        </div>
    </div>
    <p class="lead mb-0">How each of your investment accounts has done, month by month and year by year.
        <x-help-link key="investment-performance" label="How investment performance works" class="small" /></p>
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
