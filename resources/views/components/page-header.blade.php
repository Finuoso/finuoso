{{--
    The centered title block every page opens with. Was copy-pasted as
    `<div class="text-center mt-5">` into a dozen views, which is why the spacing
    had drifted three ways; .page-header in app.scss now owns both gaps — the one
    above the title and the one between title and lead.

    $slot renders under the lead, for the pages that hang something off the
    header (the dashboard's edit-mode buttons, the year picker's arrows).
--}}
@props(['title', 'lead' => null])

<div {{ $attributes->class('text-center page-header') }}>
    <h1>{{ $title }}</h1>
    @if ($lead)
        <p class="lead">{{ $lead }}</p>
    @endif
    {{ $slot }}
</div>
