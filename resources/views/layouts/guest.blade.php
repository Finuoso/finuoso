<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <title>@yield('title', 'Finuoso')</title>

    @include('partials.head-meta')
    @include('partials.theme-boot')

    @vite(['resources/css/app.scss', 'resources/js/guest.js'])
</head>
<body class="bg-body-tertiary">

{{-- The centering used to be `min-vh-100` on the row, which owned the whole viewport
     and would have pushed the footer a footer's height below the fold on every auth
     page. `body`'s flex column in app.scss owns it instead and <main> takes whatever
     the footer does not, so `h-100` here centers the card in the space above the
     footer and the page still does not scroll. --}}
<main role="main" class="container">
    <div class="row justify-content-center align-items-center h-100">
        {{-- Sign-in-card width by default, because that is what almost every page
             on this layout is. A page that is a *document* rather than a form —
             the privacy policy, the terms — overrides it: at card width a policy
             renders about 230px across, which is unreadable. --}}
        <div class="@yield('guest-column', 'col-11 col-sm-8 col-md-6 col-lg-5 col-xl-4') py-4">
            <div class="text-center mb-4">
                <img src="{{ asset('images/finuoso_logo.svg') }}" alt="Finuoso" class="auth-logo">
            </div>
            @include('partials.page-expired')

            @yield('content')
        </div>
    </div>
</main>

@include('partials.footer')

@stack('scripts')
</body>
</html>
