@php($cashIn = \App\Enums\CashFlow::Income->sectionHeading())
@php($cashOut = \App\Enums\CashFlow::Expense->sectionHeading())
@if ($data['has_accounts'])
    <div class="card-body widget-body">
        <div class="widget-lead text-center">
            <div class="widget-hero {{ $data['net'] >= 0 ? 'text-success' : 'text-danger' }}">
                @if ($data['net'] < 0)&minus;@endif<x-money :amount="abs($data['net'])" :precision="0" />
            </div>
            <p class="widget-caption">Net cash flow in {{ $data['month_label'] }}</p>
        </div>
        @php($scale = max($data['income'], $data['spending']))
        <div class="d-flex justify-content-between small">
            <span>{{ $cashIn }}</span>
            <span class="text-success"><x-money :amount="$data['income']" :precision="0" /></span>
        </div>
        <div class="progress mb-2" style="height: 8px;" role="progressbar" aria-label="{{ $cashIn }} this month"
             aria-valuenow="{{ $scale > 0 ? round(100 * $data['income'] / $scale) : 0 }}" aria-valuemin="0" aria-valuemax="100">
            <div class="progress-bar bg-success" style="width: {{ $scale > 0 ? round(100 * $data['income'] / $scale) : 0 }}%"></div>
        </div>
        <div class="d-flex justify-content-between small">
            <span>{{ $cashOut }}</span>
            <span class="text-danger"><x-money :amount="$data['spending']" :precision="0" /></span>
        </div>
        <div class="progress mb-2" style="height: 8px;" role="progressbar" aria-label="{{ $cashOut }} this month"
             aria-valuenow="{{ $scale > 0 ? round(100 * $data['spending'] / $scale) : 0 }}" aria-valuemin="0" aria-valuemax="100">
            <div class="progress-bar bg-danger" style="width: {{ $scale > 0 ? round(100 * $data['spending'] / $scale) : 0 }}%"></div>
        </div>
        <p class="text-muted small mb-0">
            <x-fit>
                {{ $data['transaction_count'] }}&nbsp;{{ Str::plural('transaction', $data['transaction_count']) }} this month (transfers excluded)
                <x-slot:compact>{{ $data['transaction_count'] }}&nbsp;{{ Str::plural('transaction', $data['transaction_count']) }} &middot; excl. transfers</x-slot:compact>
            </x-fit>
        </p>
    </div>
    <div class="card-footer text-end">
        <a href="{{ route('accounts.index') }}">All accounts &raquo;</a>
    </div>
@else
    @include('dashboard.widgets._empty', [
        'message' => 'No accounts in the ledger yet.',
        'action' => 'Set up accounts',
        'href' => route('accounts.index'),
    ])
@endif
