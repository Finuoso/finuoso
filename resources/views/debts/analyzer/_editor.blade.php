{{-- The single form: every field at once. It is how a reader changes an offer
     already analyzed (folded above the answer, so a change is one post rather
     than a walk back through every screen), where a refused post comes back
     with its messages beside the fields, and `?form=1` for anyone who would
     rather not be walked through. The fields are the walk-through's own
     partials, so the two cannot drift apart. --}}
@php($kind = $input['offer_kind'] ?? 'balance_transfer')
@php($isLoan = $kind === 'consolidation_loan')

<div class="card mb-4">
    @if ($analysis)
        <div class="card-header section-head">
            <span>The offer: {{ $analysis['kind']->label() }} at {{ rtrim(rtrim(number_format((float) $input['fee_pct'], 2), '0'), '.') }}% fee,
                @if ($isLoan)
                    {{ $input['term_months'] }} months at {{ rtrim(rtrim(number_format((float) $input['goto_apr_pct'], 4), '0'), '.') }}%
                @else
                    {{ rtrim(rtrim(number_format((float) $input['promo_apr_pct'], 4), '0'), '.') }}% for {{ $input['promo_months'] }} months,
                    then {{ rtrim(rtrim(number_format((float) $input['goto_apr_pct'], 4), '0'), '.') }}%
                @endif
            </span>
            <button type="button" class="btn btn-sm btn-outline-secondary" data-bs-toggle="collapse"
                    data-bs-target="#offerEditor" aria-expanded="false" aria-controls="offerEditor">Change the offer</button>
        </div>
    @else
        <div class="card-header">The offer</div>
    @endif
    <div @class(['collapse' => $analysis]) id="offerEditor">
        <div class="card-body">
            <form method="post" action="{{ route('debt-advisor.analyzer.analyze') }}#analysis-results" id="offerForm">
                @csrf
                <div class="row g-3">
                    <div class="col-12 col-lg-4">
                        <label class="form-label fw-bold" for="anKind">Kind of offer</label>
                        <select class="form-select" id="anKind" name="offer_kind">
                            @foreach (App\Enums\OfferKind::cases() as $case)
                                <option value="{{ $case->value }}" @selected($kind === $case->value)>
                                    {{ $case->label() }}
                                </option>
                            @endforeach
                        </select>
                    </div>
                    <div class="col-12 col-lg-4">
                        @include('debts.analyzer.fields._name')
                    </div>

                    <div class="col-12">
                        @include('debts.analyzer.fields._sources')
                    </div>
                    <div class="col-6 col-lg-3">
                        @include('debts.analyzer.fields._lump-sum')
                    </div>
                    <div class="col-6 col-lg-2">
                        @include('debts.analyzer.fields._fee-pct')
                    </div>
                    <div class="col-6 col-lg-2">
                        @include('debts.analyzer.fields._fee-min')
                    </div>
                    <div class="col-6 col-lg-2">
                        @include('debts.analyzer.fields._fee-max')
                    </div>

                    {{-- Transfer-only, like the promo fields below. Defined here so
                         the fee row ends with it: the limit caps balance plus fee.
                         Fieldsets rather than divs, and disabled rather than merely
                         hidden: a hidden input still posts, which is the action
                         modal's rule verbatim. --}}
                    <fieldset class="col-6 col-lg-3 @if ($isLoan) d-none @endif"
                              data-offer-fields="balance_transfer" @disabled($isLoan)>
                        @include('debts.analyzer.fields._credit-limit')
                    </fieldset>
                    <fieldset class="col-6 col-lg-3 @if ($isLoan) d-none @endif"
                              data-offer-fields="balance_transfer" @disabled($isLoan)>
                        @include('debts.analyzer.fields._promo-months')
                    </fieldset>
                    <fieldset class="col-6 col-lg-3 @if ($isLoan) d-none @endif"
                              data-offer-fields="balance_transfer" @disabled($isLoan)>
                        @include('debts.analyzer.fields._promo-apr')
                    </fieldset>

                    <fieldset class="col-6 col-lg-3 @unless ($isLoan) d-none @endunless"
                              data-offer-fields="consolidation_loan" @disabled(! $isLoan)>
                        @include('debts.analyzer.fields._term')
                    </fieldset>

                    <div class="col-6 col-lg-3">
                        @include('debts.analyzer.fields._goto')
                    </div>

                    <fieldset class="col-12 col-lg-6 d-flex align-items-end @if ($isLoan) d-none @endif"
                              data-offer-fields="balance_transfer" @disabled($isLoan)>
                        @include('debts.analyzer.fields._deferred')
                    </fieldset>
                </div>

                <div class="alert alert-secondary mt-3 mb-3 small @if ($isLoan) d-none @endif"
                     data-offer-note="balance_transfer">
                    @include('debts.analyzer.fields._goto-note')
                </div>

                <button type="submit" class="btn btn-primary">Analyze this offer</button>
            </form>
        </div>
        <div class="card-footer small text-muted">
            Rather be asked one question at a time?
            <a href="{{ route('debt-advisor.analyzer') }}" class="text-nowrap">Walk me through it</a>
        </div>
    </div>
</div>
