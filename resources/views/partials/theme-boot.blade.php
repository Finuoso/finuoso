@php
    // Signed-in users carry the color mode on their account so it follows them
    // between browsers; guests (login, invite accept) fall back to whatever the
    // last visit mirrored into localStorage.
    $themePreference = auth()->user()?->settings->theme->value;
@endphp

{{-- Must run before first paint, or a dark-mode load flashes white. Duplicates the
     resolution order in resources/js/theme.js, which is bundled and so arrives too
     late; the two have to agree. --}}
<script @cspNonce>
    (function () {
        const preference = @json($themePreference) ?? localStorage.getItem('finuoso-theme') ?? 'system';
        const dark = preference === 'dark'
            || (preference === 'system' && window.matchMedia('(prefers-color-scheme: dark)').matches);

        document.documentElement.dataset.themePref = preference;
        document.documentElement.setAttribute('data-bs-theme', dark ? 'dark' : 'light');
        localStorage.setItem('finuoso-theme', preference);
    })();
</script>
