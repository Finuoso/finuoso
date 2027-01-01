@php($payoff = $data['payoff'])
@if ($payoff)
    <div class="card-body widget-body">
        <div class="widget-lead text-center">
            @if ($payoff['never_pays_off'])
                <div class="widget-hero text-danger">Never</div>
                <p class="widget-caption">
                    @if ($payoff['monthly_increase_needed'] !== null)
                        <x-fit>
                            Payments don't keep up with interest — add
                            <x-money :amount="$payoff['monthly_increase_needed']" :precision="0" />/mo to make progress
                            <x-slot:compact>Add <x-money :amount="$payoff['monthly_increase_needed']" :precision="0" />/mo to make progress</x-slot:compact>
                        </x-fit>
                    @else
                        Payments don't keep up with interest
                    @endif
                </p>
            @else
                <div class="widget-hero">{{ $payoff['debt_free_date'] }}</div>
                <p class="widget-caption">
                    <x-fit>
                        @if ($payoff['leaves_loans'] && $payoff['held_balance'] <= 0)
                            The debts you're paying down clear on your current course
                        @else
                            <x-debt-free-label :held="$payoff['held_balance']" /> date on your current course
                        @endif
                        @if ($payoff['held_balance'] > 0)
                            — <x-money :amount="$payoff['held_balance']" :precision="0" /> still owed
                        @endif
                        <x-slot:compact>
                            {{-- The word stays: "Targets met" and "Debt-free" are different news. --}}
                            {{ $payoff['leaves_loans'] && $payoff['held_balance'] <= 0 ? 'Paid down' : '' }}
                            @unless ($payoff['leaves_loans'] && $payoff['held_balance'] <= 0)
                                <x-debt-free-label :held="$payoff['held_balance']" />
                            @endunless
                            on current course
                            @if ($payoff['held_balance'] > 0)
                                &middot; <x-money :amount="$payoff['held_balance']" :precision="0" /> owed
                            @endif
                        </x-slot:compact>
                    </x-fit>
                </p>
            @endif
        </div>
        <div class="d-flex justify-content-between gap-2 mb-1">
            <span>
                <x-fit>
                    <strong>Total balance</strong> across {{ $data['debt_count'] }}&nbsp;{{ Str::plural('debt', $data['debt_count']) }}
                    <x-slot:compact><strong>Balance</strong> ({{ $data['debt_count'] }}&nbsp;{{ Str::plural('debt', $data['debt_count']) }})</x-slot:compact>
                </x-fit>
            </span>
            <span class="text-nowrap"><x-money :amount="$data['total_balance']" :precision="0" /></span>
        </div>
        <div class="d-flex justify-content-between gap-2 mb-1">
            <strong>Monthly payments</strong>
            <span class="text-nowrap"><x-money :amount="$payoff['monthly_total'] + $payoff['kept_monthly']" :precision="0" /></span>
        </div>
        @unless ($payoff['never_pays_off'])
            <div class="d-flex justify-content-between gap-2">
                <strong><x-fit>Interest remaining<x-slot:compact>Interest left</x-slot:compact></x-fit></strong>
                <span class="text-nowrap"><x-money :amount="$payoff['total_interest']" :precision="0" /></span>
            </div>
        @endunless
    </div>
    <div class="card-footer text-end">
        <a href="{{ route('debt-advisor') }}">Full advisor &raquo;</a>
    </div>
@else
    @include('dashboard.widgets._empty', [
        'message' => 'No debts tracked yet.',
        'action' => 'Open the debt advisor',
        'href' => route('debt-advisor'),
    ])
@endif
