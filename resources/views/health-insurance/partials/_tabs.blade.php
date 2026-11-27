{{--
    The three health-insurance screens are one surface, so they are tabs: links
    to three real routes, declared once here (the life-insurance tabs rule).
    Plans and Care estimate edit a comparison and require one, so with none they
    render disabled rather than vanishing.
--}}
@php($tabs = [
    ['route' => 'health-insurance.index', 'label' => 'Overview'],
    ['route' => 'health-insurance.plans', 'label' => 'Plans', 'needsComparison' => true],
    ['route' => 'health-insurance.care', 'label' => 'Care estimate', 'needsComparison' => true],
])

<ul class="nav nav-tabs tab-strip mb-4">
    @foreach ($tabs as $tab)
        @php($disabled = ($tab['needsComparison'] ?? false) && $comparison === null)
        @php($current = request()->routeIs($tab['route']))
        <li class="nav-item">
            <a @class(['nav-link', 'active' => $current, 'disabled' => $disabled])
               href="{{ $disabled ? '#' : route($tab['route'], $comparison) }}"
               @if ($disabled) aria-disabled="true" tabindex="-1" @endif
               @if ($current) aria-current="page" @endif>{{ $tab['label'] }}</a>
        </li>
    @endforeach
</ul>
