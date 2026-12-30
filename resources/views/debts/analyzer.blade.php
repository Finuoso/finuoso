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
    @include('debts.analyzer._editor')
@endif

@if ($analysis)
    @php($v = $analysis['verdict'])
    @php($curve = $analysis['curve'])
    @php($best = $analysis['best_move'])
    @php($moving = $analysis['debts'])
    @php($movingBalance = (float) $moving->sum(fn ($d) => (float) $d->balance))
    {{-- The payments the table is read at. The middle one appears only for an
         offer that needs more than today's payment and less than the one it is
         asking for; it holds the two figures the verdict compares. --}}
    @php($levels = array_values(array_filter([
        ['payment' => $analysis['current_payment'], 'label' => 'what you pay now',
            'stay' => $analysis['stay_now'], 'offer' => $analysis['transfer_now']],
        $analysis['needs_more'] && $analysis['least_payment'] < $analysis['higher_payment'] - 0.005
            ? ['payment' => $analysis['least_payment'], 'label' => 'the least this offer takes',
                'stay' => $analysis['stay_least'], 'offer' => $analysis['transfer_least']]
            : null,
        $analysis['payment_differs']
            ? ['payment' => $analysis['higher_payment'], 'label' => $analysis['kind']->clearingLabel(),
                'stay' => $analysis['stay_more'], 'offer' => $analysis['transfer_more']]
            : null,
    ])))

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
            {{ count($analysis['left_behind']) === 1 ? 'which keeps' : 'each keeping' }} that share of its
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
                    @if ($best['course'] !== 'stay')
                        {{-- The offer is credited with the same-payment figure only; what
                             paying more adds is its own sentence. See the best-move
                             rule in docs/debt-rules.md. --}}
                        @if ($best['saved_vs_same_payment'] !== null)
                            At this payment the offer saves <x-money :amount="$best['saved_vs_same_payment']" />
                            against staying put.
                            @if ($best['saved_vs_today'] !== null && $best['saved_vs_today'] > $best['saved_vs_same_payment'] + 0.005)
                                Against your <x-money :amount="$analysis['current_payment']" />/mo today it saves
                                <x-money :amount="$best['saved_vs_today']" />,
                                {{ $best['saved_vs_today'] > 2 * $best['saved_vs_same_payment'] ? 'most' : 'some' }}
                                of it from paying more.
                            @endif
                        @endif
                    @elseif ($best['saved_vs_today'] !== null && $best['saved_vs_today'] > 0)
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
                            @foreach ($levels as $level)
                                <th class="text-end">Paying <x-money :amount="$level['payment']" />/mo
                                    <div class="small fw-normal text-muted">{{ $level['label'] }}</div>
                                </th>
                            @endforeach
                            {{-- The slider's column. The ones above are what the verdict
                                 paragraph talks about and must stay server-rendered. --}}
                            <th class="text-end" hidden>
                                <span data-curve-head></span>
                                <div class="small fw-normal text-muted">your choice</div>
                            </th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach (['Stay where you are' => 'stay', $analysis['kind']->courseLabel() => 'offer'] as $label => $course)
                            <tr>
                                <th scope="row">{{ $label }}</th>
                                @foreach ($levels as $level)
                                    @php($cell = $level[$course])
                                    <td class="text-end">
                                        @if ($cell === null)
                                            {{-- No such course at this payment, which is not the
                                                 same as one that never clears. The engine would run
                                                 it at its own figure and say nothing. --}}
                                            <span class="text-muted">Needs at least
                                                <x-money :amount="$analysis['least_payment']" />/mo</span>
                                        @elseif ($cell['never_pays_off'])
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
                                <td class="text-end" data-curve-cell="{{ $course }}" hidden></td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        </div>
        <div class="card-footer small text-muted">
            Total cost is interest plus fees. Both courses are paid the same each month, so the rows compare
            the offer and the columns compare the payment. Only the ticked balances are modeled — your other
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
                                        @if ($row['needs_more'])
                                            <div class="small text-muted">both at <x-money :amount="$row['least_payment']" />/mo,
                                                the least this offer takes</div>
                                        @endif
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
                Each row is its own isolated analysis at that debt's current payment, or at the least the
                offer takes where that is more, so the rows do not add up and none of them accounts for what you have already ticked. <strong>Add to this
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
