@php
    // Cookie *presence*, not Auth::viaRemember() — viaRemember() is only true
    // when the session had already died and the recaller cookie is what
    // re-authenticated the current request. A session that is still alive,
    // with an unused remember cookie sitting in the browser, would read false
    // from viaRemember() and get warned/kicked anyway, which is exactly the
    // case this is meant to catch: for a remember-me browser, the session
    // dying is not actually a sign-out, so the warning has nothing true to say.
    $rememberedInBrowser = request()->cookies->has(auth()->guard('web')->getRecallerName());
@endphp
{{-- No visible markup — resources/js/idle-session.js reads its config off this
     element's data attributes and builds its own toast on demand, since the
     warning has to coexist with whatever modal the user has open (Bootstrap
     has no stacked modals — see the confirm-handoff rule in
     docs/frontend-rules.md), which rules out pre-rendering a modal here the way
     <x-session-expiry-warning> does for the login page.

     The lifetime is handed over as data, the same reasoning as
     session-expiry-warning.blade.php: config('session.lifetime') is the same
     number the server measures idle time against, so the client cannot drift
     from the deadline it is describing. --}}
<div id="idleSessionConfig" hidden
     data-lifetime-minutes="{{ config('session.lifetime') }}"
     data-armed="{{ $rememberedInBrowser ? '0' : '1' }}">
    <form method="post" action="{{ route('logout') }}">
        @csrf
    </form>
</div>
