{{--
    One follow-up.

    The tick is a live checkbox rather than a button, and it stays a real
    <input> in print so it can be ticked with a pen — which is most of the point
    of taking the list off the screen. app.scss gives it a printable border.

    @param $item  App\Models\EnactmentItem
--}}
{{-- data-enactment-title carries the plain sentence for the Markdown copy, so
     that builder never has to scrape it back out of the styled markup. --}}
<li class="list-group-item px-0 d-flex gap-3 align-items-start"
    data-enactment-item="{{ $item->id }}" data-enactment-title="{{ $item->title }}">
    <input type="checkbox" class="form-check-input mt-1 flex-shrink-0 enactment-toggle"
           data-id="{{ $item->id }}" @checked($item->isDone())
           aria-label="Mark done: {{ $item->title }}">

    <div class="flex-grow-1">
        <div class="{{ $item->isDone() ? 'text-body-secondary text-decoration-line-through' : 'fw-semibold' }}">
            {{ $item->title }}
        </div>

        @if ($item->detail)
            <div class="small text-body-secondary">{{ $item->detail }}</div>
        @endif

        <div class="small text-body-secondary mt-1">
            <span class="badge text-bg-light fw-normal">{{ $item->kind->label() }}</span>
            {{ $item->whoWith() }}
            @if ($item->due_on)
                &mdash; by {{ $item->due_on->format('M j, Y') }}
            @endif
        </div>
    </div>

    {{-- "I already had that rate." The reader's own note about a follow-up that
         was never theirs to do, so it goes without a confirm — nothing else in
         the app reads these rows. --}}
    <button type="button" class="btn btn-sm btn-link text-body-secondary p-0 d-print-none enactment-remove"
            data-id="{{ $item->id }}" title="Remove this — it was not mine to do">
        <x-icon-trash />
        <span class="visually-hidden">Remove {{ $item->title }}</span>
    </button>
</li>
