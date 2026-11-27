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
{{-- The help pop-out: a help page drawn into its own small window, beside the
     page it describes. The app layout minus everything that is not reading —
     no navbar, no guidance banner, no footer, no feedback, explain or help
     dialog. Still the authenticated bundle and the user's own color mode and
     density, since it is the same signed-in session in a second window.

     body.help-popout is what resources/js/help-popout.js keys on to keep every
     help link inside the window and send every other link back to the opener,
     and what app.scss keys on to drop the navbar's padding. See
     docs/help-rules.md. --}}
<body class="help-popout" data-density="{{ auth()->user()->settings->density->value }}">

{{-- container-fluid, not the app's container: the window is narrow by design,
     and the stock container's 540px step would leave a fifth of a 760px window
     as margin. Reading width is the reader's to choose here — they size the window. --}}
<main role="main" class="container-fluid">
    @include('partials.page-expired')

    @yield('content')
</main>

<div class="toast-container position-fixed bottom-0 end-0 p-3" id="toastContainer" style="z-index: 1090"></div>

{{-- A pop-out can sit open for hours, which is exactly when the session runs
     out under it — so the idle warning arms here as it does in the app layout. --}}
<x-idle-session-config />

@stack('scripts')
</body>
</html>
