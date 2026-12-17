@props(['title'])

{{-- The one place the settings tabs are declared. Each tab is its own route, so
     Fortify's POST → redirect → back flows land on the right tab with no active-tab
     state to carry; Invitations deliberately stays outside this shell. --}}
@php
    $tabs = [
        ['route' => 'settings.general', 'label' => 'General'],
        ['route' => 'settings.tools', 'label' => 'Tools'],
        ['route' => 'settings.appearance', 'label' => 'Appearance'],
        ['route' => 'settings.import-mappings', 'label' => 'Import Memory'],
        ['route' => 'settings.security', 'label' => 'Security'],
        ['route' => 'settings.data', 'label' => 'Your data'],
    ];

    // An operator's package may add tabs (finuoso.extensions.settings_tabs, see
    // docs/access-rules.md). They sit before About, which stays last.
    $tabs = [
        ...$tabs,
        ...config('finuoso.extensions.settings_tabs', []),
        ['route' => 'settings.about', 'label' => 'About'],
    ];

    // Demo mode has no account to secure and no data of the reader's to export
    // or delete, so neither tab is offered.
    if (config('finuoso.demo.snapshot')) {
        $tabs = array_values(array_filter(
            $tabs,
            fn (array $tab) => ! in_array($tab['route'], ['settings.security', 'settings.data'], true),
        ));
    }
@endphp

{{-- mt-3 matches .page-header, which is the only reason the settings shell used
     to start flush against the navbar while every other page had air above it. --}}
<h1 class="h3 mt-3 mb-4">Settings</h1>

<div class="row">
    <div class="col-lg-3 mb-4">
        <nav class="nav nav-pills tab-strip settings-nav" aria-label="Settings sections">
            @foreach ($tabs as $tab)
                <a class="nav-link {{ request()->routeIs($tab['route']) ? 'active' : '' }}"
                   href="{{ route($tab['route']) }}"
                   @if (request()->routeIs($tab['route'])) aria-current="page" @endif>{{ $tab['label'] }}</a>
            @endforeach
        </nav>
    </div>

    <div class="col-lg-9">
        <h2 class="h4 mb-3">{{ $title }}</h2>
        {{ $slot }}
    </div>
</div>
