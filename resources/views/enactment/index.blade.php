@extends('layouts.app')

@section('title', 'Finuoso: Follow-up items')

@section('content')
{{--
    What applying a plan or a strategy left the reader to do out in the world.

    The app writes a proposal onto the stored records and every projection then
    treats it as fact — a plan can put 4.9% on a card the issuer still charges
    22.9% on. This page is the record that nobody has made that claim true yet,
    and it is deliberately inert: ticking a row moves no figure anywhere. See
    docs/enactment-rules.md.

    Batches come from the controller already grouped by the apply that produced
    them, because a batch is one promise made on one date.
--}}
<x-page-header title="Follow-up items"
               lead="Finuoso has already changed your records. These are the things only you can do." />

<div class="d-flex justify-content-end gap-2 mb-3 d-print-none">
    @if ($batches->isNotEmpty())
        {{-- Two plain buttons rather than an Export modal: the report needed one
             because Export was a single control in a crowded toolbar, and there
             is nothing to choose between here. Nothing chains, so this does not
             count towards the confirm-handoff rule's third instance. --}}
        <button type="button" class="btn btn-sm btn-outline-secondary" id="copyFollowUps"
                data-copy-label="Copy as a checklist">Copy as a checklist</button>
        <button type="button" class="btn btn-sm btn-outline-secondary" id="printFollowUps">Print</button>
    @endif
</div>

@if ($batches->isEmpty())
    <div class="alert alert-secondary">
        Nothing to do out in the world right now. When you apply a debt plan or a retirement
        strategy, whatever it needs you to arrange yourself shows up here.
    </div>
@else
    <p class="small text-body-secondary d-none d-print-block">
        Finuoso &mdash; follow-ups, printed {{ App\Support\UserClock::today()->format('M j, Y') }}.
    </p>

    @foreach ($batches as $batch)
        @php($first = $batch->first())
        <div class="card mb-3 enactment-batch" data-enactment-batch="{{ $first->source_label }}">
            <div class="card-header">
                <strong>{{ $first->source_label }}</strong>
                <span class="text-body-secondary small">
                    {{-- The verb comes from the item, not from here: a close-out
                         is "recorded", a plan or strategy "applied". See
                         EnactmentItem::sourceVerb(). --}}
                    &mdash; {{ $first->sourceVerb() }} {{ App\Support\UserClock::local($first->applied_at)->format('M j, Y') }}
                </span>
            </div>
            <div class="card-body py-2">
                <ul class="list-group list-group-flush">
                    @foreach ($batch as $item)
                        @include('enactment.partials._item', ['item' => $item])
                    @endforeach
                </ul>
            </div>
        </div>
    @endforeach
@endif

@if ($done->isNotEmpty())
    {{-- Ticked rows only ever grow, so they ship shut behind a count — the
         treatment the guidance page's Dismissed section already gets. The
         markup must carry `collapsed` alongside aria-expanded="false" or the
         Show/Hide label starts inverted. --}}
    <div class="card d-print-none">
        <div class="card-header section-head">
            <span>Done <span class="text-body-secondary">({{ $done->count() }})</span></span>
            <button class="btn btn-sm btn-outline-secondary collapse-toggle collapsed" type="button"
                    data-bs-toggle="collapse" data-bs-target="#doneFollowUps"
                    aria-expanded="false" aria-controls="doneFollowUps">
                <span class="when-collapsed">Show</span>
                <span class="when-expanded">Hide</span>
            </button>
        </div>
        <div class="card-body py-2 collapse" id="doneFollowUps">
            <ul class="list-group list-group-flush">
                @foreach ($done as $item)
                    @include('enactment.partials._item', ['item' => $item])
                @endforeach
            </ul>
        </div>
    </div>
@endif
@endsection

@push('scripts')
<script type="module" @cspNonce>
window.wireEnactmentList(document);

// window.print() rather than printFromModal(): there is no modal to close
// first, and the beforeprint/afterprint light-theme flip report-print.js binds
// is global, so it applies here for free.
document.getElementById('printFollowUps')?.addEventListener('click', () => window.print());

const copy = document.getElementById('copyFollowUps');

copy?.addEventListener('click', async () => {
    const ok = await window.copyEnactmentList(document);

    // The button says so itself rather than raising a toast: the reader is
    // looking straight at it, and a toast would be the third thing on screen
    // saying something about a list they are trying to read.
    copy.textContent = ok ? 'Copied' : 'Could not copy';
    setTimeout(() => { copy.textContent = copy.dataset.copyLabel; }, 2000);
});
</script>
@endpush
