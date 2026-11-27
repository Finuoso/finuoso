{{--
    The three life-insurance screens are one surface, so they read as tabs rather
    than as a page with two drill-downs hanging off it. Server-rendered links to
    three real routes, not Bootstrap's JS tab plugin: each tab is a full page with
    its own URL, which is what makes them bookmarkable, back-button-able, and what
    lets a form on one of them redirect back to itself.

    Declared once here — the settings shell does the same for its tabs — so adding
    a screen is one line rather than three files kept in step.

    Needs Analysis is the one route that requires a scenario, so with none it
    renders disabled rather than vanishing: the strip is the page's identity and
    should not change shape depending on how much data you have.
--}}
@php($tabs = [
    ['route' => 'life-insurance.index', 'label' => 'Overview'],
    ['route' => 'life-insurance.needs', 'label' => 'Needs Analysis', 'needsScenario' => true],
    ['route' => 'insurance.plans.index', 'label' => 'Coverage Plans'],
])

<ul class="nav nav-tabs tab-strip mb-4">
    @foreach ($tabs as $tab)
        @php($disabled = ($tab['needsScenario'] ?? false) && $scenario === null)
        @php($current = request()->routeIs($tab['route']))
        <li class="nav-item">
            <a @class(['nav-link', 'active' => $current, 'disabled' => $disabled])
               href="{{ $disabled ? '#' : route($tab['route'], $scenario) }}"
               @if ($disabled) aria-disabled="true" tabindex="-1" @endif
               @if ($current) aria-current="page" @endif>{{ $tab['label'] }}</a>
        </li>
    @endforeach
</ul>
