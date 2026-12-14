{{--
    The ledger's six filters, written once and rendered twice: into the inline bar,
    where the ladder decides which of them the width can afford, and into
    #ledgerFilterModal, which always renders the lot.

    One file rather than two copies because the roster is the thing that must not
    drift. App\Support\LedgerFilter declares six fields and applies six clauses; a
    seventh added to only one of the forms would be a filter that silently disappears at
    one viewport width and works at another, which is a wrong answer with no symptom.
    LedgerTest drives its assertion off LedgerFilter::rules() for the same reason.

    $stacked picks the presentation, and it is more than a class swap: the bar has no
    room for labels and leans on aria-label, while the modal has the room and a visible
    label is better than a screen-reader-only one wherever it fits. It also decides
    whether the ladder applies at all — a field is only ever cut from the bar.

    $idPrefix keeps the two renders' ids apart. Sharing `name` across two <form>s is
    fine — only the submitted form's fields are sent — but sharing an id is not, and a
    duplicated `for=` silently points every label at the first match.
--}}
@props(['filters', 'categories', 'stacked' => false, 'idPrefix' => ''])

@php
    use App\Support\LedgerFilterLadder;

    $id = fn (string $name) => $idPrefix === '' ? $name : $idPrefix.ucfirst($name);

    // Once a field is active it stops being a control on the bar at all — its value is
    // shown as a chip instead, read-only there, so a reader can never open its dropdown,
    // pick something new and have the page look filtered to a value that was never
    // submitted. Editing an already-active filter's value in place goes through
    // #ledgerFilterModal, which always draws every field regardless. `from`/`to` are one
    // filter for this purpose, matching how the chip above bundles them into one clause.
    $activeOnBar = fn (string $field) => match ($field) {
        'from', 'to' => ($filters['from'] ?? null) !== null || ($filters['to'] ?? null) !== null,
        default => ($filters[$field] ?? null) !== null,
    };

    // A hidden field still posts, which is the whole reason the ladder is safe: a
    // filter whose control the width could not afford keeps its value and rides along
    // on the next submit. See LedgerFilterLadder.
    $cell = fn (string $field, string $extra = '') => trim(
        ($stacked
            ? 'mb-3'
            : ($activeOnBar($field) ? 'd-none' : LedgerFilterLadder::fieldClass($field))
        ).' '.$extra
    );
    $control = $stacked ? '' : ' form-control-sm';
    $select = $stacked ? '' : ' form-select-sm';
@endphp

<div class="{{ $cell('from') }}">
    @if ($stacked)
        <label class="form-label" for="{{ $id('from') }}">From</label>
    @endif
    <input type="date" class="form-control{{ $control }}" id="{{ $id('from') }}" name="from"
           value="{{ $filters['from'] ?? '' }}" aria-label="From date">
</div>
<div class="{{ $cell('to') }}">
    @if ($stacked)
        <label class="form-label" for="{{ $id('to') }}">To</label>
    @endif
    <input type="date" class="form-control{{ $control }}" id="{{ $id('to') }}" name="to"
           value="{{ $filters['to'] ?? '' }}" aria-label="To date">
</div>
{{-- Condensed rather than cut for two whole rungs: a category filter is the one that
     turns the ledger into an answer, so it outlasts the date range despite costing
     about as much as one date field. The width cap lives in app.scss and only applies
     to the bar — see the ledger filter rule for why it is load-bearing there and
     pointless here, where the field has a dialog's whole width to itself. --}}
<div class="{{ $cell('category') }}">
    @if ($stacked)
        <label class="form-label" for="{{ $id('category') }}">Category</label>
    @endif
    <select data-category-picker class="form-select{{ $select }}" id="{{ $id('category') }}" name="category" aria-label="Category filter">
        <x-category-options :categories="$categories" :selected="$filters['category'] ?? null"
                           placeholder="All categories" />
    </select>
</div>
<div class="{{ $cell('search') }}">
    @if ($stacked)
        <label class="form-label" for="{{ $id('search') }}">Search</label>
    @endif
    <input type="search" class="form-control{{ $control }}" id="{{ $id('search') }}" name="search"
           placeholder="Payee or memo" value="{{ $filters['search'] ?? '' }}" aria-label="Search">
</div>
{{-- Modal-only, at every width: a status is a mode a reader sets once and leaves, so
     a control for it earns none of the room it would cost on the bar. It is still
     *rendered* into the bar's form, as d-none — a display:none field still posts, so
     the bar's own Filter button carries the status along instead of resetting it. --}}
<div class="{{ $cell('status') }}">
    @if ($stacked)
        <label class="form-label" for="{{ $id('status') }}">Status</label>
    @endif
    <select class="form-select{{ $select }}" id="{{ $id('status') }}" name="status" aria-label="Status filter">
        @foreach (\App\Enums\LedgerStatusFilter::cases() as $case)
            <option value="{{ $case->value }}"
                    @selected(($filters['status'] ?? \App\Enums\LedgerStatusFilter::All->value) === $case->value)>{{ $case->label() }}</option>
        @endforeach
    </select>
</div>
{{-- The bank-sync review queue: rows a feed wrote that have no category yet. Modal-only
     like Status, for the same reason, and usually reached by the ledger header's
     "N need a category" link rather than set by hand. Where bank sync is off there is
     nothing it could match, so it is carried as a hidden field instead of offered:
     the roster stays whole in both forms and no reader is shown a filter about a
     feature the server does not have. --}}
@if (config('finuoso.bank_sync.enabled'))
    <div class="{{ $cell('review') }}">
        <div class="form-check">
            <input type="checkbox" class="form-check-input" id="{{ $id('review') }}" name="review" value="1"
                   @checked($filters['review'] ?? false)>
            <label class="form-check-label" for="{{ $id('review') }}">From the bank, no category yet</label>
        </div>
    </div>
@else
    <input type="hidden" name="review" value="{{ ($filters['review'] ?? false) ? '1' : '' }}">
@endif
