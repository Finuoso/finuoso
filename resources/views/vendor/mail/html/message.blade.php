{{--
    The framework's message layout, published for its footer alone: it said
    "All rights reserved", which the AGPL makes untrue. The line is the page
    footer's (partials/footer), the copyright holder and this version's source,
    on every Markdown mail. Everything else is the framework's copy unchanged;
    the components it calls still come from the framework.
--}}
<x-mail::layout>
{{-- Header --}}
<x-slot:header>
<x-mail::header :url="config('app.url')">
{{ config('app.name') }}
</x-mail::header>
</x-slot:header>

{{-- Body --}}
{!! $slot !!}

{{-- Subcopy --}}
@isset($subcopy)
<x-slot:subcopy>
<x-mail::subcopy>
{!! $subcopy !!}
</x-mail::subcopy>
</x-slot:subcopy>
@endisset

{{-- Footer --}}
<x-slot:footer>
<x-mail::footer>
© {{ date('Y') }} Finuoso Labs, LLC. · [Source Code]({{ App\Support\SourceCode::url() }})
</x-mail::footer>
</x-slot:footer>
</x-mail::layout>
