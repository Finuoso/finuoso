{{--
    What repeats in the ledger and is not on this page yet. Nothing is added by
    itself: Add opens the ordinary dialog filled in, and a paycheck is kept from
    its latest deposit (the bill-suggestion rule in docs/bills-rules.md).
--}}
<div class="card mb-4" id="billSuggestions">
    <div class="card-header">Found in your ledger</div>
    <ul class="list-group list-group-flush">
        @foreach ($suggestions as $suggestion)
            @php
                $charge = $suggestion->charge;
                $category = $categories->find($suggestion->categoryId);
            @endphp
            {{-- Stacked on a phone: three buttons beside it leave the name a sliver. --}}
            <li class="list-group-item d-flex flex-column flex-md-row justify-content-between align-items-md-center gap-2">
                <div>
                    {{ $charge->name }}
                    @if ($suggestion->isPaycheck())<span class="badge text-bg-success">Paycheck</span>@endif
                    <div class="small text-muted">{{ ucfirst($charge->sentence($suggestion->isPaycheck())) }}</div>
                </div>
                <div class="d-flex flex-wrap flex-shrink-0 gap-2">
                    @if ($suggestion->isPaycheck())
                        <form method="post" action="{{ route('bills.suggestions.paycheck') }}">
                            @csrf
                            <input type="hidden" name="merchant" value="{{ $suggestion->merchantKey }}">
                            <input type="hidden" name="frequency" value="{{ $suggestion->frequency()->value }}">
                            <button type="submit" class="btn btn-sm btn-outline-primary" aria-label="Add {{ $charge->name }}">Add</button>
                        </form>
                    @else
                        <button type="button" class="btn btn-sm btn-outline-primary" aria-label="Add {{ $charge->name }}"
                                data-bs-toggle="modal" data-bs-target="#billModal" data-mode="new"
                                data-name="{{ $charge->name }}"
                                data-merchant="{{ $suggestion->merchantKey }}"
                                data-amount="{{ \App\Support\Money::plain($suggestion->amount) }}"
                                data-varies="{{ $suggestion->varies ? '1' : '0' }}"
                                data-frequency="{{ $suggestion->frequency()->value }}"
                                data-second-day="{{ $suggestion->secondDay() }}"
                                data-next-due="{{ $suggestion->nextOn->toDateString() }}"
                                data-category="{{ $category?->id }}"
                                data-account="{{ $suggestion->accountId }}">Add</button>
                    @endif
                    <form method="post" action="{{ route('bills.suggestions.refuse') }}" class="d-flex gap-2">
                        @csrf
                        <input type="hidden" name="merchant" value="{{ $suggestion->merchantKey }}">
                        <input type="hidden" name="direction" value="{{ $suggestion->direction->value }}">
                        <input type="hidden" name="frequency" value="{{ $suggestion->frequency()->value }}">
                        <button type="submit" class="btn btn-sm btn-outline-secondary" name="answer" value="later"
                                aria-label="Not now for {{ $charge->name }}">Not now</button>
                        <button type="submit" class="btn btn-sm btn-outline-secondary" name="answer" value="never"
                                aria-label="Don't suggest {{ $charge->name }} again">Don't suggest again</button>
                    </form>
                </div>
            </li>
        @endforeach
    </ul>
</div>
