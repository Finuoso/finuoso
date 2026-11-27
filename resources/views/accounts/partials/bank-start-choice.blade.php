{{-- One ledger choice's "Import from" (ConnectionsPanel::starts()): a sentence
     saying what the server will do, and only where there is a real choice, a
     Change link opening the alternatives. A first feed into a ledger that
     already exists is the exception: its default is a reading of the owner's
     own history, so the alternatives are drawn open ($choice['ask']) with the
     suggestion picked. The default posts nothing, so the server's own rule
     decides; nothing before the connection's oldest fetched day
     ($start['floor']) is offered, because nothing older exists. $field and
     $idPrefix let the setup form post one date per bank account. --}}
@php
    $field ??= 'sync_from';
    $idPrefix ??= 'syncFrom';
    $ask = $choice['ask'] ?? false;
@endphp
<div class="small">
    <span class="fw-semibold">Import from</span>
    <span class="text-muted" data-start-readout>{{ $choice['default']['readout'] ?? '' }}</span>
    @if ($choice['options'] !== [] && ! $ask)
        <button type="button" class="btn btn-link btn-sm p-0 align-baseline" data-start-change aria-expanded="false">Change</button>
    @endif
</div>
@if ($choice['options'] !== [])
    <div class="mt-1" data-start-options @if (! $ask) hidden @endif>
        @if ($ask)
            <div class="small text-muted">This ledger already exists, so choose how far back the bank's transactions go:</div>
        @endif
        @foreach ($choice['options'] as $option)
            <div class="form-check">
                <input class="form-check-input" type="radio" name="{{ $field }}" autocomplete="off"
                       id="{{ $idPrefix }}{{ $remote->id }}-{{ $option['key'] }}"
                       value="{{ $option['value'] }}"
                       data-date="{{ $option['date'] }}"
                       data-readout="{{ $option['readout'] }}"
                       @checked($option['key'] === 'default')>
                <label class="form-check-label small" for="{{ $idPrefix }}{{ $remote->id }}-{{ $option['key'] }}">{{ $option['label'] }}@if ($ask && $option['key'] === 'default') <span class="text-muted">(suggested)</span>@endif</label>
            </div>
        @endforeach
        <div class="form-check">
            <input class="form-check-input" type="radio" name="{{ $field }}" value="" autocomplete="off"
                   id="{{ $idPrefix }}{{ $remote->id }}-other" data-start-custom>
            <label class="form-check-label small" for="{{ $idPrefix }}{{ $remote->id }}-other">Another date</label>
            <input type="date" class="form-control form-control-sm w-auto mt-1" data-start-date disabled
                   min="{{ $start['floor'] }}" max="{{ $start['today'] }}" aria-label="Import from date for {{ $remote->name }}">
        </div>
    </div>
@endif
