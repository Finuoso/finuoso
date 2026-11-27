{{--
    The one place the debt advisor's tab list is declared, exactly as
    insurance/partials/_tabs.blade.php is for that surface.

    Three real routes rather than Bootstrap's tab plugin: each tab is a full
    page with its own URL, which is what makes them bookmarkable and lets a
    form on one redirect back to itself. .active comes from routeIs().

    Only Plans is gated, and on debts rather than on a plan — a plan with no
    debts to act on has nothing to say.
--}}
@php($tabs = [
    ['route' => 'debt-advisor', 'label' => 'Overview'],
    ['route' => 'debt-advisor.debts', 'label' => 'Debts'],
    // The analyzer is reached from the Plans tab and saves into it, so it
    // keeps that tab lit rather than leaving the strip with nothing active.
    ['route' => 'debt-plans.index', 'label' => 'Plans', 'needsDebts' => true,
     'also' => ['debt-advisor.analyzer', 'debt-advisor.analyzer.*']],
])

<ul class="nav nav-tabs tab-strip mb-4">
    @foreach ($tabs as $tab)
        @php($disabled = ($tab['needsDebts'] ?? false) && $debts->isEmpty())
        @php($current = request()->routeIs($tab['route'], ...($tab['also'] ?? [])))
        <li class="nav-item">
            <a @class(['nav-link', 'active' => $current, 'disabled' => $disabled])
               href="{{ $disabled ? '#' : route($tab['route']) }}"
               @if ($disabled) aria-disabled="true" tabindex="-1" @endif
               @if ($current) aria-current="page" @endif>{{ $tab['label'] }}</a>
        </li>
    @endforeach
</ul>
