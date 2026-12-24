{{--
    The portfolio tool's header and its two tabs, declared once here (the
    insurance tools' arrangement). An account's worksheet sits under Accounts.
--}}
@php($tabs = [
    ['route' => 'portfolio.index', 'label' => 'Overview', 'active' => ['portfolio.index']],
    ['route' => 'portfolio.accounts', 'label' => 'Accounts', 'active' => ['portfolio.accounts', 'portfolio.accounts.*']],
])

<x-page-header title="Portfolio Management">
    <p class="lead mb-0">What each investment account holds against the mix you are aiming for, and what to buy or sell to get back to it.
        <x-help-link key="portfolio" label="How portfolio management works" class="small" /></p>
</x-page-header>

<ul class="nav nav-tabs tab-strip mt-3 mb-4">
    @foreach ($tabs as $tab)
        @php($isCurrent = request()->routeIs(...$tab['active']))
        <li class="nav-item">
            <a @class(['nav-link', 'active' => $isCurrent]) href="{{ route($tab['route']) }}"
               @if ($isCurrent) aria-current="page" @endif>{{ $tab['label'] }}</a>
        </li>
    @endforeach
</ul>
