@if ($data['has_data'])
    <div class="card-body widget-body">
        <div class="widget-lead text-center">
            <div class="widget-hero {{ $data['net_worth'] >= 0 ? 'text-success' : 'text-danger' }}">
                <x-money :amount="$data['net_worth']" :precision="0" />
            </div>
            <p class="widget-caption">Net worth today</p>
        </div>
        @if ($data['has_accounts'])
            <div class="d-flex justify-content-between mb-1">
                <span>Accounts</span>
                <span><x-money :amount="$data['account_total']" :precision="0" /></span>
            </div>
        @endif
        <div class="d-flex justify-content-between mb-1">
            <span>Retirement</span>
            <span><x-money :amount="$data['retirement_total']" :precision="0" /></span>
        </div>
        <div class="d-flex justify-content-between">
            <span>Debts</span>
            <span class="{{ $data['debt_total'] > 0 ? 'text-danger' : '' }}">&minus;<x-money :amount="$data['debt_total']" :precision="0" /></span>
        </div>
    </div>
    @if ($data['has_accounts'])
        <div class="card-footer text-end">
            <a href="{{ route('accounts.index') }}">All accounts &raquo;</a>
        </div>
    @endif
@elseif ($data['has_accounts'])
    @include('dashboard.widgets._empty', [
        'message' => 'Add accounts, retirement accounts, or debts to see your net worth.',
        'action' => 'Set up accounts',
        'href' => route('accounts.index'),
    ])
@else
    @include('dashboard.widgets._empty', [
        'message' => 'Add retirement accounts or debts to see your net worth.',
        'action' => 'Set up retirement',
        'href' => route('retirement.index'),
    ])
@endif
