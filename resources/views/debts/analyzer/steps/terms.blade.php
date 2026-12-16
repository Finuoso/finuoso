{{-- What the offer says on its front: the fee, and the promotion or the term.
     The rate that follows is the next screen's, since the offer seldom says it. --}}
<div class="row g-3">
    @if ($isLoan)
        <div class="col-6 col-md-4">
            @include('debts.analyzer.fields._term')
        </div>
    @else
        <div class="col-6 col-md-4">
            @include('debts.analyzer.fields._promo-months')
        </div>
        <div class="col-6 col-md-4">
            @include('debts.analyzer.fields._promo-apr')
        </div>
    @endif
    <div class="col-12"></div>
    <div class="col-12 col-md-4">
        @include('debts.analyzer.fields._fee-pct')
    </div>
    <div class="col-6 col-md-4">
        @include('debts.analyzer.fields._fee-min')
    </div>
    <div class="col-6 col-md-4">
        @include('debts.analyzer.fields._fee-max')
    </div>
    @unless ($isLoan)
        <div class="col-12 col-md-6">
            @include('debts.analyzer.fields._credit-limit')
        </div>
    @endunless
    <div class="col-12 col-md-6">
        @include('debts.analyzer.fields._name')
    </div>
</div>
