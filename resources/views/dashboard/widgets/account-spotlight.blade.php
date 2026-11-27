@if ($data['missing'])
    @include('dashboard.widgets._empty', [
        'message' => 'This account no longer exists.',
        'action' => 'Choose another account',
        'choose' => true,
    ])
@else
    <div class="card-body widget-body">
        <div class="widget-lead text-center">
            <div class="widget-hero {{ $data['account']->type->balanceColorClass($data['balance']) }}">
                <x-money :amount="$data['balance']" :precision="0" />
            </div>
            <p class="widget-caption">
                <x-fit>
                    Current balance &middot; <x-money :amount="$data['cleared']" :precision="0" /> cleared
                    <x-slot:compact><x-money :amount="$data['cleared']" :precision="0" /> cleared</x-slot:compact>
                </x-fit>
            </p>
        </div>
        @if ($data['transactions']->isNotEmpty())
            <h6>Recent transactions</h6>
            @foreach ($data['transactions'] as $transaction)
                <div class="d-flex justify-content-between small mb-1">
                    <span class="text-truncate me-2" title="{{ $transaction->payee }}">
                        <span class="text-muted">{{ $transaction->date->format('M j') }}</span>
                        {{ $transaction->payee }}
                    </span>
                    <span class="text-nowrap {{ $transaction->amount >= 0 ? 'text-success' : '' }}">
                        <x-money :amount="$transaction->amount" :precision="0" />
                    </span>
                </div>
            @endforeach
        @else
            <p class="text-muted small mb-0">No transactions yet.</p>
        @endif
    </div>
    <div class="card-footer text-end">
        <a href="{{ route('ledger.index', $data['account']) }}">Open ledger &raquo;</a>
    </div>
@endif
