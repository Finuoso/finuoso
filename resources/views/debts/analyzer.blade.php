@extends('layouts.app')

@section('title', 'Finuoso: Offer Analyzer')

@section('main-class', 'container-fluid container-cards')

@section('content')
@include('debts.partials._header', ['carryStaleNudge' => false])

<div class="section-head mb-3">
    <h2 class="h5 mb-0">Offer analyzer</h2>
    <a href="{{ route('debt-plans.index') }}" class="btn btn-sm btn-outline-secondary">Back to plans</a>
</div>

@if ($debts->isEmpty())
    <div class="card">
        <div class="card-body text-center">
            <p class="mb-3">Add a debt first — the analyzer compares an offer against a balance you hold.</p>
            <a href="{{ route('debt-advisor.debts') }}" class="btn btn-primary">Add a debt</a>
        </div>
    </div>
@else
    @php($kind = $input['offer_kind'] ?? 'balance_transfer')
    {{-- What is ticked, and with what amount. A fresh page opens with nothing
         ticked — this is an evaluation of an offer against balances you choose,
         not a default guess, and "Tick at least one balance to move" is the
         validation that already covers an empty submit. --}}
    @php($ticked = collect($input['sources'] ?? [])
        ->mapWithKeys(fn ($row) => [(int) $row['debt_id'] => $row['amount'] ?? null]))

    <div class="card mb-4">
        <div class="card-header">The offer</div>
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
                        <label class="form-label fw-bold" for="anName">Name it
                            <span class="text-muted fw-normal">(optional)</span></label>
                        <input type="text" class="form-control" id="anName" name="name" maxlength="60"
                               value="{{ $input['name'] ?? '' }}" placeholder="Transferred balance">
                    </div>

                    {{-- A checkbox per debt carrying the id in its own name, with
                         its amount disabled alongside, so an unticked row submits
                         nothing at all. The action modal's contract verbatim —
                         no fieldset cloner, no array bookkeeping. --}}
                    <div class="col-12">
                        <label class="form-label fw-bold">Balances to move</label>
                        <div class="form-text mt-0 mb-2">One offer often clears several balances — a
                            consolidation loan always does. Tick each one and leave its amount blank to move
                            the lot; a partial move leaves you with two balances and two minimums.</div>
                        @foreach ($debts as $debt)
                            @php($on = $ticked->has($debt->id))
                            <div class="d-flex flex-wrap align-items-center gap-2 mb-1" data-multi-row>
                                <div class="form-check mb-0">
                                    <input class="form-check-input" type="checkbox" data-multi-check
                                           id="anSrc{{ $debt->id }}"
                                           name="sources[{{ $loop->index }}][debt_id]"
                                           value="{{ $debt->id }}"
                                           data-committed="{{ app(\App\Services\DebtPayoffCalculator::class)->committedPayment($debt) }}"
                                           @checked($on)>
                                    <label class="form-check-label" for="anSrc{{ $debt->id }}">
                                        {{ $debt->name }} —
                                        {{ Illuminate\Support\Number::currency((float) $debt->balance) }}
                                        at {{ rtrim(rtrim($debt->apr_pct, '0'), '.') }}%
                                    </label>
                                </div>
                                <div class="input-group input-group-sm flex-grow-0" style="width: 9rem;">
                                    <span class="input-group-text">$</span>
                                    <input type="text" inputmode="decimal" class="form-control money-input"
                                           data-multi-amount placeholder="all of it"
                                           aria-label="Amount to move from {{ $debt->name }}"
                                           name="sources[{{ $loop->index }}][amount]"
                                           value="{{ $ticked[$debt->id] ?? '' }}" @disabled(! $on)>
                                </div>
                            </div>
                        @endforeach
                        <div class="form-text" data-source-minimums></div>
                    </div>
                    <div class="col-6 col-lg-3">
                        <label class="form-label" for="anLumpSum">Cash you would put in now
                            <span class="text-muted fw-normal">(optional)</span></label>
                        <div class="input-group"><span class="input-group-text">$</span>
                            <input type="text" inputmode="decimal" class="form-control money-input"
                                   id="anLumpSum" name="lump_sum" value="{{ ($input['lump_sum'] ?? null) ?: '' }}"></div>
                        @if ($goalSeeds)
                            <div class="form-text">
                                From savings:
                                @foreach ($goalSeeds as $seed)
                                    <button type="button" class="btn btn-link btn-sm p-0 align-baseline"
                                            data-seed-amount="{{ $seed['amount'] }}"
                                            data-seed-target="#anLumpSum">{{ $seed['name'] }}
                                        ({{ Illuminate\Support\Number::currency($seed['amount']) }})</button>@if (! $loop->last),@endif
                                @endforeach
                            </div>
                        @endif
                        <div class="form-text">Keep enough back for emergencies, or the debt comes straight
                            back.</div>
                    </div>
                    <div class="col-6 col-lg-2">
                        <label class="form-label fw-bold" for="anFeePct">Fee</label>
                        <div class="input-group">
                            <input type="number" step="0.01" min="0" max="100" class="form-control"
                                   id="anFeePct" name="fee_pct" value="{{ $input['fee_pct'] ?? 3 }}" required>
                            <span class="input-group-text">%</span>
                        </div>
                        <div class="form-text">Charged to both courses, and before the transfer — it is a
                            percentage of what moves, so paying down first is cheaper.</div>
                    </div>
                    <div class="col-6 col-lg-2">
                        <label class="form-label" for="anFeeMin">Minimum fee</label>
                        <div class="input-group"><span class="input-group-text">$</span>
                            <input type="text" inputmode="decimal" class="form-control money-input"
                                   id="anFeeMin" name="fee_min" value="{{ $input['fee_min'] ?? '' }}"></div>
                    </div>
                    <div class="col-6 col-lg-2">
                        <label class="form-label" for="anFeeMax">Fee cap</label>
                        <div class="input-group"><span class="input-group-text">$</span>
                            <input type="text" inputmode="decimal" class="form-control money-input"
                                   id="anFeeMax" name="fee_max" value="{{ $input['fee_max'] ?? '' }}"></div>
                    </div>

                    {{-- Transfer-only, like the promo fields below. Defined here so
                         the fee row ends with it: the limit caps balance plus fee. --}}
                    @php($isLoan = $kind === 'consolidation_loan')
                    <fieldset class="col-6 col-lg-3 @if ($isLoan) d-none @endif"
                              data-offer-fields="balance_transfer" @disabled($isLoan)>
                        <label class="form-label" for="anCreditLimit">Credit limit
                            <span class="text-muted fw-normal">(optional)</span></label>
                        <div class="input-group"><span class="input-group-text">$</span>
                            <input type="text" inputmode="decimal" class="form-control money-input"
                                   id="anCreditLimit" name="credit_limit" value="{{ $input['credit_limit'] ?? '' }}"></div>
                        <div class="form-text">The new card's limit. The balance and the fee both have to fit
                            under it, so only that much moves.</div>
                    </fieldset>

                    {{-- Transfer-only. Fieldsets rather than divs, and disabled
                         rather than merely hidden: a hidden input still posts,
                         which is the action modal's rule verbatim. --}}
                    <fieldset class="col-6 col-lg-3 @if ($isLoan) d-none @endif"
                              data-offer-fields="balance_transfer" @disabled($isLoan)>
                        <label class="form-label fw-bold" for="anPromoMonths">Promotion lasts</label>
                        <div class="input-group">
                            <input type="number" min="1" max="60" class="form-control" id="anPromoMonths"
                                   name="promo_months" value="{{ $input['promo_months'] ?? 12 }}">
                            <span class="input-group-text">mo</span>
                        </div>
                    </fieldset>
                    <fieldset class="col-6 col-lg-3 @if ($isLoan) d-none @endif"
                              data-offer-fields="balance_transfer" @disabled($isLoan)>
                        <label class="form-label fw-bold" for="anPromoApr">Promotional APR</label>
                        <div class="input-group">
                            <input type="number" step="0.0001" min="0" max="100" class="form-control"
                                   id="anPromoApr" name="promo_apr_pct" value="{{ $input['promo_apr_pct'] ?? 0 }}">
                            <span class="input-group-text">%</span>
                        </div>
                    </fieldset>

                    {{-- Loan-only. --}}
                    <fieldset class="col-6 col-lg-3 @unless ($isLoan) d-none @endunless"
                              data-offer-fields="consolidation_loan" @disabled(! $isLoan)>
                        <label class="form-label fw-bold" for="anTermMonths">Loan term</label>
                        <div class="input-group">
                            <input type="number" min="1" max="480" class="form-control" id="anTermMonths"
                                   name="term_months" value="{{ $input['term_months'] ?? 36 }}">
                            <span class="input-group-text">mo</span>
                        </div>
                    </fieldset>

                    <div class="col-6 col-lg-3">
                        <label class="form-label fw-bold" for="anGotoApr">
                            <span data-offer-label="balance_transfer" @if ($isLoan) hidden @endif>Rate after the promotion</span>
                            <span data-offer-label="consolidation_loan" @unless ($isLoan) hidden @endunless>Loan APR</span>
                        </label>
                        <div class="input-group">
                            <input type="number" step="0.0001" min="0" max="100" class="form-control"
                                   id="anGotoApr" name="goto_apr_pct" value="{{ $input['goto_apr_pct'] ?? '' }}" required>
                            <span class="input-group-text">%</span>
                        </div>
                    </div>

                    <fieldset class="col-12 col-lg-6 d-flex align-items-end @if ($isLoan) d-none @endif"
                              data-offer-fields="balance_transfer" @disabled($isLoan)>
                        <div class="form-check">
                            <input class="form-check-input" type="checkbox" id="anDeferred"
                                   name="deferred_interest" value="1" @checked($input['deferred_interest'] ?? false)>
                            <label class="form-check-label fw-bold" for="anDeferred">Interest is deferred, not waived</label>
                            <div class="form-text">Store and medical cards, typically. Miss the deadline and every
                                month of interest since the start is charged at once.</div>
                        </div>
                    </fieldset>
                </div>

                <div class="alert alert-secondary mt-3 mb-3 small @if ($isLoan) d-none @endif"
                     data-offer-note="balance_transfer">
                    <strong>The rate after the promotion is the number that decides this</strong> — more than the
                    fee, and by a wide margin. It is in the offer's terms rather than on the front of it. If you
                    cannot find it, assume the card's standard purchase rate.
                </div>

                <button type="submit" class="btn btn-primary">Analyze this offer</button>
            </form>
        </div>
    </div>
@endif

@if ($analysis)
    @php($v = $analysis['verdict'])
    @php($curve = $analysis['curve'])
    @php($best = $analysis['best_move'])
    @php($moving = $analysis['debts'])
    @php($movingBalance = (float) $moving->sum(fn ($d) => (float) $d->balance))

    <div id="analysis-results" class="alert alert-{{ $v->tone }}">
        <h5 class="alert-heading">{{ $v->headline }}</h5>
        <p class="mb-0">{{ $v->detail }}</p>
    </div>

    @if ($analysis['left_behind'] !== [])
        {{-- The limit, not the reader, decided how much moves: say so and say
             what stays, before any figure that already assumes it. --}}
        <div class="alert alert-warning" data-left-behind>
            <strong>Not everything fits under the
                <x-money :amount="$analysis['credit_limit']" /> limit.</strong>
            @php($stays = collect($analysis['left_behind'])
                ->map(fn ($row) => Illuminate\Support\Number::currency($row['amount']).' stays on '.$row['name']
                    .' at '.rtrim(rtrim(number_format($row['apr_pct'], 2), '0'), '.').'%')
                ->join(', ', ' and '))
            It holds <x-money :amount="$analysis['moved']" /> plus the
            <x-money :amount="$analysis['fee']" /> fee, so {{ $stays }},
            {{ count($analysis['left_behind']) === 1 ? 'which keeps its' : 'each keeping its' }} minimum
            payment. Every figure below moves only what fits.
        </div>
    @endif

    @if ($best)
        <div class="card mb-4 border-primary">
            <div class="card-body">
                <h3 class="h6 text-uppercase text-muted mb-2">The best move you can fund</h3>
                <p class="fs-5 mb-2">
                    <strong>{{ $best['label'] }}</strong>, paying
                    <strong><x-money :amount="$best['payment']" />/mo</strong> —
                    <x-money :amount="$best['total_cost']" /> in interest and fees,
                    @if (($best['held_balance'] ?? 0) > 0)
                        targets met by {{ $best['debt_free_date'] }} (<x-money :amount="$best['held_balance']" /> still owed).
                    @else
                        clear by {{ $best['debt_free_date'] }}.
                    @endif
                </p>
                <p class="mb-0 text-muted">
                    That is the most your budget covers.
                    @if ($analysis['capacity']->unlinkedMinimums > 0)
                        {{-- The conservative reading, said out loud: see the
                             unlinked-line rule in docs/debt-rules.md. --}}
                        It counts <x-money :amount="$analysis['capacity']->unlinkedMinimums" />/mo of minimums
                        on debts not linked to a budget category as paid out of income budgeted to nothing; if a
                        budget line already pays them, <a href="{{ route('debt-advisor.debts') }}">linking those
                        debts to it</a> can raise this.
                    @endif
                    @if ($best['saved_vs_today'] !== null && $best['saved_vs_today'] > 0)
                        It saves <x-money :amount="$best['saved_vs_today']" /> against staying put at
                        <x-money :amount="$analysis['current_payment']" />/mo.
                    @endif
                    @if ($best['crossover_payment'] !== null)
                        Below about <x-money :amount="$best['crossover_payment']" />/mo the two courses swap.
                    @endif
                </p>
            </div>
        </div>
    @endif

    <div class="card mb-4">
        <div class="card-header">What each payment level costs</div>
        <div class="card-body">
            @include('debts.partials._payment-axis', [
                'curve' => $curve,
                'selectedPayment' => $analysis['selected_payment'],
            ])
        </div>
        <div class="card-footer small text-muted">
            Every point on this curve is a full projection, not a line drawn between two of them — the
            slider only ever picks one that was calculated. Bands are drawn to the nearest
            {{ Illuminate\Support\Number::currency($curve['step'], precision: 0) }}.
        </div>
    </div>

    <div class="card mb-4">
        <div class="card-header">
            @if ($moving->count() === 1)
                {{ $moving->first()->name }} —
                <x-money :amount="$moving->first()->balance" /> at
                {{ rtrim(rtrim($moving->first()->apr_pct, '0'), '.') }}%
            @else
                {{ $moving->count() }} balances —
                <x-money :amount="$movingBalance" /> in total,
                of which <x-money :amount="$analysis['moved']" /> would move
            @endif
        </div>
        <div class="card-body p-0">
            <div class="table-responsive">
                <table class="table mb-0">
                    <thead>
                        <tr>
                            <th></th>
                            <th class="text-end">Paying <x-money :amount="$analysis['current_payment']" />/mo
                                <div class="small fw-normal text-muted">what you pay now</div>
                            </th>
                            @if ($analysis['payment_differs'])
                                <th class="text-end">Paying <x-money :amount="$analysis['higher_payment']" />/mo
                                    <div class="small fw-normal text-muted">
                                        {{ $analysis['kind']->clearingLabel() }}</div>
                                </th>
                            @endif
                            {{-- The slider's column. The two above are the ones the verdict
                                 paragraph talks about and must stay server-rendered. --}}
                            <th class="text-end" hidden>
                                <span data-curve-head></span>
                                <div class="small fw-normal text-muted">your choice</div>
                            </th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ([
                            'Stay where you are' => ['stay_now', 'stay_more', 'stay'],
                            $analysis['kind']->courseLabel() => ['transfer_now', 'transfer_more', 'offer'],
                        ] as $label => $keys)
                            <tr>
                                <th scope="row">{{ $label }}</th>
                                @foreach (array_slice($keys, 0, 2) as $i => $key)
                                    @if ($i === 1 && ! $analysis['payment_differs'])
                                        @continue
                                    @endif
                                    @php($cell = $analysis[$key])
                                    <td class="text-end">
                                        @if ($cell['never_pays_off'])
                                            <span class="text-danger">Never paid off</span>
                                        @else
                                            <div class="fs-5 fw-bold"><x-money :amount="$cell['total_cost']" /></div>
                                            <div class="small text-muted">
                                                {{ $cell['debt_free_date'] }} · {{ $cell['months'] }} months
                                                @if ($cell['fees'] > 0)
                                                    · incl. <x-money :amount="$cell['fees']" /> fee
                                                @endif
                                            </div>
                                            @if ($cell['deferred_at_risk'] > 0)
                                                <div class="small text-danger">
                                                    + <x-money :amount="$cell['deferred_at_risk']" /> deferred interest
                                                </div>
                                            @endif
                                        @endif
                                    </td>
                                @endforeach
                                <td class="text-end" data-curve-cell="{{ $keys[2] }}" hidden></td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        </div>
        <div class="card-footer small text-muted">
            Total cost is interest plus fees. Both courses are paid the same each month, so the columns compare
            the offer and the rows compare the payment. Only the ticked balances are modeled — your other
            debts are left out so the offer is the only thing changing.
        </div>
    </div>

    @if ($analysis['fee_in_months'] !== null)
        <p class="text-muted">
            The <x-money :amount="$analysis['fee']" /> fee is worth about
            <strong>{{ $analysis['fee_in_months'] }} months</strong> of interest at
            {{ $moving->count() === 1 ? 'your current rate' : 'what these balances charge today' }}. A
            promotion shorter than that cannot pay for the fee, however good it looks.
        </p>
    @endif

    @if (! empty($analysis['per_debt']))
        <div class="card mb-4">
            <div class="card-header">
                This same offer, against the debts you did not tick
            </div>
            <div class="card-body p-0">
                <div class="table-responsive">
                    <table class="table table-sm mb-0">
                        <thead>
                            <tr>
                                <th>Debt</th>
                                <th class="text-end">Balance</th>
                                <th class="text-end">Fee</th>
                                <th class="text-end">Staying</th>
                                <th class="text-end">Taking it</th>
                                <th class="text-end">Difference</th>
                                <th></th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach ($analysis['per_debt'] as $row)
                                <tr>
                                    <th scope="row" class="fw-normal">{{ $row['name'] }}
                                        <span class="text-muted small">at
                                            {{ rtrim(rtrim(number_format($row['apr_pct'], 2), '0'), '.') }}%</span>
                                    </th>
                                    <td class="text-end"><x-money :amount="$row['balance']" />
                                        @if ($row['left_behind'] > 0)
                                            <div class="small text-muted">only <x-money :amount="$row['moved']" /> fits</div>
                                        @endif
                                    </td>
                                    <td class="text-end"><x-money :amount="$row['fee']" /></td>
                                    <td class="text-end">
                                        @if ($row['stay_cost'] === null)
                                            <span class="text-danger">Never paid off</span>
                                        @else
                                            <x-money :amount="$row['stay_cost']" />
                                        @endif
                                    </td>
                                    <td class="text-end">
                                        @if ($row['offer_cost'] === null)
                                            <span class="text-danger">Never paid off</span>
                                        @else
                                            <x-money :amount="$row['offer_cost']" />
                                        @endif
                                    </td>
                                    <td class="text-end">
                                        @if ($row['saving'] === null)
                                            <span class="text-muted">—</span>
                                        @else
                                            <span class="text-{{ $row['saving'] > 0 ? 'success' : 'danger' }}">
                                                {{ $row['saving'] > 0 ? 'saves' : 'costs' }}
                                                <x-money :amount="abs($row['saving'])" />
                                            </span>
                                        @endif
                                    </td>
                                    <td class="text-end">
                                        {{-- Not a joint figure: this re-runs the same
                                             analysis with one more balance ticked. --}}
                                        <button type="button" class="btn btn-sm btn-outline-secondary"
                                                data-add-source="{{ $row['id'] }}">Add to this offer</button>
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            </div>
            <div class="card-footer small text-muted">
                Each row is its own isolated analysis at that debt's current payment, so the rows do not add
                up and none of them accounts for what you have already ticked. <strong>Add to this
                offer</strong> answers the joint question properly, by running the whole analysis again with
                that balance included.
            </div>
        </div>
    @endif

    @php($overBudget = $analysis['selected_payment'] - $analysis['capacity']->fundedCeiling())

    <form method="post" action="{{ route('debt-advisor.analyzer.save') }}" class="row g-2 align-items-end">
        @csrf
        @foreach (['offer_kind', 'name', 'lump_sum', 'fee_pct', 'fee_min', 'fee_max', 'credit_limit',
                   'promo_months', 'promo_apr_pct', 'term_months', 'goto_apr_pct'] as $field)
            <input type="hidden" name="{{ $field }}" value="{{ $input[$field] }}">
        @endforeach
        {{-- Rows keep the index they were posted under; an unticked row was never
             posted, so a gap here is the ordinary state. --}}
        @foreach ($input['sources'] as $i => $source)
            <input type="hidden" name="sources[{{ $i }}][debt_id]" value="{{ $source['debt_id'] }}">
            <input type="hidden" name="sources[{{ $i }}][amount]" value="{{ $source['amount'] }}">
        @endforeach
        <input type="hidden" name="deferred_interest" value="{{ $input['deferred_interest'] ? 1 : 0 }}">
        {{-- The level the analysis was read at. A plan paid at a different one
             would contradict the page that produced it. --}}
        <input type="hidden" name="payment" value="{{ $analysis['selected_payment'] }}" data-curve-payment>
        <div class="col-auto">
            <label class="form-label fw-bold mb-1" for="anPlanName">Keep this as a plan</label>
            <input type="text" class="form-control" id="anPlanName" name="plan_name" maxlength="60"
                   placeholder="{{ $analysis['kind']->label() }}">
        </div>
        <div class="col-auto">
            <button type="submit" class="btn btn-outline-primary">Save as a plan</button>
        </div>
        <div class="col-12">
            <div class="form-text">Saving it puts the offer alongside your other plans, where it is compared
                against every debt you hold rather than just the ones you ticked — this page answers whether
                the offer is worth taking, a plan answers what it does to everything else. It is saved at the
                payment the slider is on.</div>
            @unless ($analysis['capacity']->blind())
                {{-- Follows the slider, so it cannot go stale the moment the
                     reader moves the payment it is talking about. --}}
                <div class="form-text text-warning-emphasis" data-curve-overbudget
                     @if ($overBudget <= 0.005) hidden @endif>
                    This plan assumes <span data-curve-overbudget-payment>{{ Illuminate\Support\Number::currency($analysis['selected_payment']) }}</span>/mo,
                    which is <span data-curve-overbudget-amount>{{ Illuminate\Support\Number::currency(max(0, $overBudget)) }}</span>/mo
                    more than your budget covers.
                </div>
            @endunless
        </div>
    </form>

    @if ($best && $best['course'] === 'stay')
        <div class="alert alert-secondary mt-4">
            The best move here is to <strong>stay put and pay more</strong>, and there is nothing to save as a
            plan for that — a payment against your whole portfolio is an extra payment, not an offer. Set it
            on the <a href="{{ route('debt-advisor.debts') }}">Debts tab</a>, where your budget already works
            out what is available.
        </div>
    @endif
@endif
@endsection

@push('scripts')
@if ($analysis)
    <script type="module" @cspNonce>
        window.initPaymentCurve(@js($analysis['curve']));
    </script>
@endif
@endpush
