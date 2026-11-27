{{--
    The four headline figures for one budget year, on the manage screen's
    one-card-per-year list. _scenario-stats' opposite number, same shape.

    Stats only, no charts: this screen is for comparing years at a glance, and a
    chart each is both slow and more page than that needs. Labels come from
    CashFlow::totalLabel() so the card speaks the user's own cash-flow
    vocabulary — never the six words themselves.
--}}
@php($remaining = \App\Support\BudgetRemaining::of($cashFlows))
@php($budgeted = \App\Support\BudgetRemaining::budgeted($cashFlows))
<div class="row text-center g-2">
    @foreach ([\App\Enums\CashFlow::Income, \App\Enums\CashFlow::Expense, \App\Enums\CashFlow::Transfer] as $flow)
        <div class="col-6 col-md-3">
            <div class="fs-5"><x-money :amount="$cashFlows[$flow->value] ?? 0" /></div>
            <div class="text-muted small">{{ $flow->totalLabel() }}</div>
        </div>
    @endforeach
    <div class="col-6 col-md-3">
        <div class="fs-5 fw-bold {{ \App\Support\BudgetRemaining::tint($remaining, $budgeted) }}">
            @if ($budgeted)
                <x-money :amount="$remaining" />
            @else
                &mdash;
            @endif
        </div>
        <div class="text-muted small">Budget Remaining</div>
    </div>
</div>
