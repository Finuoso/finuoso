{{--
    Icons, the web app manifest and the install-related meta tags. Extracted rather than
    written twice: layouts/app and layouts/guest had byte-identical heads, and a sign-in
    page that installs under a different icon than the app behind it is exactly the kind
    of drift a shared partial exists to prevent.

    theme-color is a static value in both color modes, which is correct rather than a
    shortcut. It tints the strip of browser UI against the top of the page — and that is
    the navbar, which partials/nav pins to data-bs-theme="dark" whatever <html> says. So
    this deliberately does *not* belong in partials/theme-boot alongside the preference
    resolution; it has nothing to resolve. The value is --bs-tertiary-bg under dark,
    and public/site.webmanifest carries the same one.
--}}
<link rel="icon" href="{{ asset('favicon.ico') }}" sizes="32x32">
<link rel="icon" type="image/png" href="{{ asset('images/icons/favicon-32.png') }}" sizes="32x32">
<link rel="icon" type="image/png" href="{{ asset('images/icons/favicon-16.png') }}" sizes="16x16">
<link rel="apple-touch-icon" href="{{ asset('images/icons/apple-touch-icon.png') }}">
<link rel="manifest" href="{{ asset('site.webmanifest') }}">

<meta name="theme-color" content="#2b3035">

{{-- mobile-web-app-capable is the standard; the apple- prefixed twin is still what iOS
     below 16.4 reads for a chrome-free launch, so both are needed for now. --}}
<meta name="mobile-web-app-capable" content="yes">
<meta name="apple-mobile-web-app-capable" content="yes">
<meta name="apple-mobile-web-app-title" content="Finuoso">
