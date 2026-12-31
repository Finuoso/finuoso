@php
    $bills = $data['bills'];
    $payday = $data['payday'];
@endphp
@if ($data['any'])
    <div class="card-body">
        @forelse ($bills->take(5) as $row)
            <div class="d-flex justify-content-between gap-2 small mb-2">
                <span class="text-truncate" title="{{ $row['bill']->name }}">{{ $row['bill']->name }}</span>
                <span class="text-nowrap">
                    <span class="{{ $row['due']->on->lessThan($data['today']) ? 'text-danger' : 'text-muted' }}">{{ $row['due']->on->format('M j') }}</span>
                    &middot; <x-money :amount="$row['due']->amount" :precision="0" />
                </span>
            </div>
        @empty
            <p class="text-muted small mb-2">Nothing is due in the next 30 days.</p>
        @endforelse
        @if ($bills->count() > 5)
            <div class="small text-muted mb-2">And {{ $bills->count() - 5 }} more</div>
        @endif
        @if ($payday)
            <div class="d-flex justify-content-between gap-2 small border-top pt-2">
                <span class="text-truncate">Next payday</span>
                <span class="text-nowrap">{{ $payday['due']->on->format('M j') }} &middot; <x-money :amount="$payday['due']->amount" :precision="0" /></span>
            </div>
        @endif
    </div>
    <div class="card-footer text-end">
        <a href="{{ route('bills.index') }}">All bills &raquo;</a>
    </div>
@else
    @include('dashboard.widgets._empty', [
        'message' => 'No bills yet.',
        'action' => 'Add a bill',
        'href' => route('bills.index'),
    ])
@endif
