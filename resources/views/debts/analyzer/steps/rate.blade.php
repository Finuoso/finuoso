{{-- A screen of its own because it decides the answer: the worked example in
     the transfer analyzer rule swings by about $1,900 on this one figure. --}}
@unless ($isLoan)
    <div class="alert alert-secondary small">
        @include('debts.analyzer.fields._goto-note')
    </div>
@endunless
<div class="row g-3">
    <div class="col-12 col-md-4">
        @include('debts.analyzer.fields._goto')
        @if ($isLoan)
            <div class="form-text">The loan's fixed rate, from its offer or agreement.</div>
        @endif
    </div>
    @unless ($isLoan)
        <div class="col-12 col-md-8 d-flex align-items-end">
            <div>@include('debts.analyzer.fields._deferred')</div>
        </div>
    @endunless
</div>
