{{-- What a user agrees to before a bank is connected or repaired, worded by
     App\BankSync\BankConsentTerms::sections(), which also hashes these exact
     words into the record. Printed into a <template> per provider; the connect
     modal and bank-widget.js copy it into place. Change the wording there,
     never here, or the hash stops describing what was shown. The consent rule
     in docs/bank-sync-rules.md. --}}
<div class="bank-consent-terms small" data-consent-version="{{ $version }}">
    <h6 class="fw-bold">{{ $terms['title'] }}</h6>
    <p>{{ $terms['intro'] }}</p>
    @foreach ($terms['sections'] as $section)
        <p class="mb-1 fw-bold">{{ $section['heading'] }}</p>
        @isset($section['text'])
            <p>{{ $section['text'] }}</p>
        @endisset
        @isset($section['items'])
            <ul class="ps-3">
                @foreach ($section['items'] as $item)
                    <li>
                        @if (! empty($item['url']))
                            <a href="{{ $item['url'] }}" target="_blank" rel="noopener noreferrer">{{ $item['name'] }}</a>,
                        @else
                            {{ $item['name'] }},
                        @endif
                        {{ $item['text'] }}
                    </li>
                @endforeach
            </ul>
        @endisset
    @endforeach
    <p><a href="{{ route('legal.show', 'privacy') }}" target="_blank" rel="noopener">{{ $terms['policy'] }}</a></p>
    <p class="mb-0">{{ $terms['acceptance'] }}</p>
</div>
