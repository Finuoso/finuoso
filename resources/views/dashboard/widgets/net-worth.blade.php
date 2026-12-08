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
        {{-- The switch sits on the row it governs, and only once there is
             something to switch: a reader with no assets sees no row at all.
             It decides what the server totals, so it reloads rather than
             toggling a class — the debt.axis_plans shape. See the asset rule
             in docs/asset-rules.md. --}}
        @if ($data['has_assets'])
            <div class="d-flex justify-content-between align-items-center mb-1">
                <div class="form-check form-switch mb-0">
                    <input class="form-check-input" type="checkbox" role="switch" id="netWorthAssets"
                           data-view-pref="dashboard.net_worth_assets" data-view-pref-reload
                           @checked($data['asset_total'] !== null)>
                    <label class="form-check-label" for="netWorthAssets">Property</label>
                </div>
                @if ($data['asset_total'] !== null)
                    <span><x-money :amount="$data['asset_total']" :precision="0" /></span>
                @else
                    <span class="text-muted small">not counted</span>
                @endif
            </div>
        @endif
        <div class="d-flex justify-content-between">
            <span>Debts</span>
            <span class="{{ $data['debt_total'] > 0 ? 'text-danger' : '' }}">&minus;<x-money :amount="$data['debt_total']" :precision="0" /></span>
        </div>
    </div>
    <div class="card-footer d-flex justify-content-between">
        <a href="{{ route('assets.index') }}">
            @if ($data['has_assets'])
                Assets &raquo;
            @else
                <x-fit>Add a home or car &raquo;<x-slot:compact>Add assets &raquo;</x-slot:compact></x-fit>
            @endif
        </a>
        @if ($data['has_accounts'])
            <a href="{{ route('accounts.index') }}">All accounts &raquo;</a>
        @endif
    </div>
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
