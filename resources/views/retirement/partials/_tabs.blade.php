{{--
    The one place the retirement planner's tab list is declared, exactly as
    debts/partials/_tabs.blade.php and insurance/partials/_tabs.blade.php are
    for those surfaces.

    Three real routes rather than Bootstrap's tab plugin: each tab is a full
    page with its own URL, which is what makes them bookmarkable and lets a
    form on one redirect back to itself. .active comes from routeIs().

    Only Strategies is gated, and on accounts rather than on the situation — a
    strategy is a proposal about money, and with no accounts there is nothing
    for it to propose anything about. Disabled rather than hidden: the strip is
    the page's identity and should not change shape.
--}}
@php($tabs = [
    ['route' => 'retirement.index', 'label' => 'Overview'],
    ['route' => 'retirement.accounts', 'label' => 'Accounts'],
    ['route' => 'retirement.strategies.index', 'label' => 'Strategies', 'needsAccounts' => true,
     'also' => ['retirement.strategies.*']],
])

<ul class="nav nav-tabs tab-strip mb-4">
    @foreach ($tabs as $tab)
        @php($disabled = ($tab['needsAccounts'] ?? false) && $accounts->isEmpty())
        @php($current = request()->routeIs($tab['route'], ...($tab['also'] ?? [])))
        <li class="nav-item">
            <a @class(['nav-link', 'active' => $current, 'disabled' => $disabled])
               href="{{ $disabled ? '#' : route($tab['route']) }}"
               @if ($disabled) aria-disabled="true" tabindex="-1" @endif
               @if ($current) aria-current="page" @endif>{{ $tab['label'] }}</a>
        </li>
    @endforeach
</ul>
