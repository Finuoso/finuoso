{{-- The one footer, included by both layouts. It carries no margin of its own on
     purpose: its top padding *is* the air every page was missing under its last
     card, so a page ends in a sentence rather than against the viewport edge.

     Policy links come from the same config the About page reads and are filtered
     the same way — a footer is where a public-facing app is expected to carry
     them, and until they are configured there is nothing to show and the row
     simply does not render. --}}
@php
    $footerLinks = array_filter(
        config('finuoso.about.links', []),
        fn ($link) => ($link['url'] ?? '') !== '',
    );
@endphp
<footer class="app-footer">
    <div class="container text-center small text-body-secondary">
        @if ($footerLinks !== [])
            <ul class="app-footer-links list-inline mb-2">
                @foreach ($footerLinks as $link)
                    {{-- The label sits on the anchor's own line: broken across lines it
                         picks up the indentation as trailing whitespace, which is
                         underlined along with the words. --}}
                    {{-- A new tab only for a link that actually leaves: these default
                         to documents this app serves itself, and sending somebody to
                         a second tab to read your own privacy policy is a small rudeness
                         — while an operator who points FINUOSO_PRIVACY_URL at their own
                         site still gets the behaviour that suits an external page. --}}
                    @php $external = (bool) parse_url($link['url'], PHP_URL_HOST); @endphp
                    <li class="list-inline-item">
                        <a href="{{ $link['url'] }}" class="link-secondary"
                           @if ($external) target="_blank" rel="noopener noreferrer" @endif>{{ $link['label'] }}</a>
                    </li>
                @endforeach
            </ul>
        @endif
        {{-- The software's copyright holder, the same on every install — not who
             runs this one, which the legal pages name (about.operator_name).
             Never "All rights reserved", which the AGPL makes untrue, and no
             longer "Free software under the GNU AGPL" either, which read as a
             statement about the hosted service's price: the license is stated
             on About's License card. The link is the AGPL's offer of this
             version's source (App\Support\SourceCode), so it is on every page,
             signed in or not. --}}
        <p class="mb-0">&copy; {{ now()->year }} Finuoso Labs, LLC. &middot; <a href="{{ App\Support\SourceCode::url() }}" class="link-secondary" target="_blank" rel="noopener noreferrer">Source Code</a></p>
    </div>
</footer>
