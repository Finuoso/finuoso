{{--
    What a budget line is made of: its budget's own items, then the repeating
    charges its ledger shows (App\Services\CategoryMakeup). Shared by the
    Next-Year Planner's questioned rows and the Category Detail report, so the
    same line is described the same way on both. The ledger's repeating charges
    are a reading, never a verdict: "none since" is the wording, and the reader
    decides what it means.

    Expects $items, $recurring, $categoryId and $itemizeYear (the budget year
    whose itemize popup the link opens). $itemizeLink false leaves the link to
    a page that draws its own.
--}}
@php($money0 = fn ($amount) => \Illuminate\Support\Number::currency((float) $amount, precision: 0))
@if ($items !== [])
    <div class="small text-secondary mt-1">
        Made up of:
        @foreach ($items as $item)
            {{ $item['name'] }} {{ $money0($item['amount']) }}@if (! $loop->last) &middot; @endif
        @endforeach
    </div>
@endif
@if ($recurring !== [])
    <div class="small text-secondary mt-1">
        Repeating in the ledger:
        <ul class="list-unstyled mb-0">
            @foreach ($recurring as $charge)
                <li>{{ $charge->name }}, {{ $charge->sentence() }}</li>
            @endforeach
        </ul>
        @if ($itemizeLink ?? true)
        <a href="{{ route('budget.index', ['year' => $itemizeYear, 'itemize' => $categoryId]) }}"
           class="d-print-none">Open this line's items in {{ $itemizeYear }}</a>
        @endif
    </div>
@endif
