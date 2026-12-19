{{-- What a user agrees to before a bank is connected or repaired, worded by
     App\BankSync\BankConsentTerms::sections(), which also hashes these exact
     words into the record. Printed into a <template> per provider; bank-connect.js
     copies it into the connect modal's agreement step. Change the wording there,
     never here, or the hash stops describing what was shown.

     Two layers (the layered notice rule in docs/bank-sync-rules.md): the summary
     is what the reader sees, the full terms sit one click below it in a native
     disclosure, which needs no script and is announced as expandable. --}}
<div class="bank-consent-terms" data-consent-version="{{ $version }}">
    <dl class="bank-consent-summary mb-2">
        @foreach ($terms['summary'] as $line)
            <dt>{{ $line['label'] }}</dt>
            <dd>{{ $line['text'] }}</dd>
        @endforeach
    </dl>
    <details class="bank-consent-full small mb-3">
        <summary>Read the full terms</summary>
        <div class="border rounded p-2 mt-2 bg-body-tertiary">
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
                                    <a href="{{ $item['url'] }}" target="_blank" rel="noopener noreferrer">{{ $item['name'] }}</a>
                                @else
                                    {{ $item['name'] }}
                                @endif
                                {{ $item['text'] }}
                            </li>
                        @endforeach
                    </ul>
                @endisset
            @endforeach
            <p class="mb-0"><a href="{{ route('legal.show', 'privacy') }}" target="_blank" rel="noopener">{{ $terms['policy'] }}</a></p>
        </div>
    </details>
    <p class="small text-body-secondary mb-0">{{ $terms['acceptance'] }}</p>
</div>
