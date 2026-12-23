<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <title>@yield('title', 'Finuoso')</title>

    @include('partials.head-meta')
    @include('partials.theme-boot')

    @vite(['resources/css/app.scss', 'resources/js/app.js'])
</head>
<body data-density="{{ auth()->user()->settings->density->value }}" @if (config('finuoso.demo.snapshot')) data-demo @endif @if (config('finuoso.category_search')) data-category-search @endif @if (auth()->user()->settings->timezone === null && ! config('finuoso.demo.snapshot')) data-timezone-url="{{ route('settings.timezone.detect') }}" @endif>

@include('partials.nav')

{{-- Still the one place page width is decided; the yield is what lets a page opt out
     rather than a second place that caps. A page whose content is one of the wide grids
     declares @section('main-class', 'container-fluid container-grid') — or
     'container-fluid container-cards' — see the wide-grid rule in docs/frontend-rules.md. Everything
     else takes the fallback and stays at a reading width, and the default lives here, in
     that fallback, so there is nowhere else to keep it. --}}
<main role="main" class="@yield('main-class', 'container')">
    {{-- Demo mode's own line: sample data, nothing saved. Renders nothing
         unless finuoso.demo.snapshot is on. --}}
    @include('partials.demo-banner')

    {{-- Banners an operator's package adds (finuoso.extensions.banners, see
         docs/access-rules.md), such as one saying the account is read-only.
         Nothing here on an install that adds none. --}}
    @foreach (config('finuoso.extensions.banners', []) as $banner)
        @include($banner)
    @endforeach

    {{-- Inside main for the same reason as the banner below — it takes the page's
         own width — and above it, since a post that was thrown away is more urgent
         than a suggestion. Renders nothing unless the flash is set. --}}
    @include('partials.page-expired')

    {{-- Included unconditionally and gated by its view composer, which renders
         nothing on any page but the user's landing one. Inside main so it takes
         the page's own width, and above the content so it sits over the page
         header rather than being buried under a screen of grid. --}}
    {{-- Above the guidance banner: it speaks once per sign-in at most, so on the
         one page it appears it is the newer thing to read. Gated by its view
         composer, which renders nothing except on the first page after a
         sign-in. --}}
    <x-sign-in-prompt />

    <x-guidance-banner />

    @yield('content')
</main>

@include('partials.footer')

{{-- Global, self-contained — no page-specific data — so it renders once here
     rather than being duplicated onto every page, the same reasoning as
     <x-guidance-banner /> above. Opened from the navbar's Feedback item. --}}
<x-feedback-modal />

{{-- The one "show my math" dialog. Global for the same reason as the modal
     above, and rendered on every page rather than only the two that currently
     carry links: it holds no page data, and a third surface adding a link then
     costs exactly the link. Guest pages have no figures to explain and so do not
     get it. --}}
<x-explain-modal />

{{-- Its sibling — what a thing is, rather than how a figure was reached. Global
     for the same reason and on the same terms: it holds no page data, so a page
     adding a <x-help-link> costs exactly the link. --}}
<x-help-modal />

{{-- The chooser behind every guidance Dismiss button, global for the same
     reason: one serves the banner, the Next Steps widget and /guidance alike. --}}
<x-guidance-dismiss-modal />

{{-- Its sibling: what an act-in-place button will do, before it does it. --}}
<x-guidance-act-modal />

{{-- Fixed, out of page flow so a status message never shifts surrounding content
     the way an inline alert or header text does. --}}
<div class="toast-container position-fixed bottom-0 end-0 p-3" id="toastContainer" style="z-index: 1090"></div>

{{-- Config for the idle-session warning (resources/js/idle-session.js) — a
     sibling to the login page's <x-session-expiry-warning>, not the same
     mechanism: that one is about a stale CSRF token and disarms itself over
     HTTPS, this one is about the session itself expiring and is exactly as
     real over HTTPS as over HTTP. --}}
@unless (config('finuoso.demo.snapshot'))
    <x-idle-session-config />
@endunless

@php
    // Fortify and laravel/passkeys flash raw slugs from their own redirects rather
    // than human-readable messages; every controller in this app flashes text directly.
    $flashStatus = [
        'password-updated' => 'Password updated.',
        'passkey-deleted' => 'Passkey removed.',
    ][session('status')] ?? session('status');
@endphp
@if ($flashStatus)
    <script @cspNonce>
        document.addEventListener('DOMContentLoaded', () => window.showToast(@json($flashStatus)));
    </script>
@endif

{{-- Dialogs a component owns but must not render where it is placed: a modal
     written inside a card header would inherit the header's type settings.
     x-action-chooser pushes its chooser here. --}}
@stack('modals')

@stack('scripts')
</body>
</html>
