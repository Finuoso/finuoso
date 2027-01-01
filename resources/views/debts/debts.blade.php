@extends('layouts.app')

@section('title', 'Finuoso: Debts')

@section('main-class', 'container-fluid container-cards')

@section('content')
@include('debts.partials._header')

<x-guidance-arrival :arrival="$arrival" />

<div class="card mb-4">
    <div class="card-header section-head">
        Debts
        <x-sort-restore for="debtsTable" />
        <span class="d-flex gap-2">
            {{-- Every figure below is held on trust: nothing moves a balance as
                 payments are made, a linked card included. See the balance
                 freshness rule in docs/debt-rules.md. --}}
            <a class="btn btn-sm btn-outline-secondary" href="{{ route('balances.index') }}">Update balances</a>
            <button type="button" class="btn btn-sm btn-primary" data-bs-toggle="modal" data-bs-target="#debtModal" data-mode="new">Add Debt</button>
        </span>
    </div>
    <div class="card-body p-0">
        @if ($debts->isEmpty())
            <p class="text-muted text-center my-3">No debts entered — add one to see payoff projections.</p>
        @else
            <div class="table-responsive">
                <table class="table table-hover mb-0" id="debtsTable" data-sortable>
                    <thead>
                        <tr>
                            <x-sort-th>Name</x-sort-th>
                            <x-sort-th type="number" class="text-end">Balance</x-sort-th>
                            <x-sort-th type="number" class="text-end d-none d-sm-table-cell">APR</x-sort-th>
                            <x-sort-th type="number" class="text-end d-none d-sm-table-cell">Minimum Payment</x-sort-th>
                            <th></th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($debts as $debt)
                            <tr @class(['table-warning' => $arrival?->highlights($debt->id, 'debt_ids')])>
                                <td data-sort-value="{{ $debt->name }}">
                                    {{ $debt->name }}
                                    @if ($debt->category)
                                        <div class="small text-muted">{{ $debt->category->name }}</div>
                                    @endif
                                    @if ($debt->account)
                                        <div class="small text-muted">Linked to {{ $debt->account->name }}</div>
                                    @endif
                                    @if ($debt->asset)
                                        <div class="small text-muted">Pays for <a href="{{ route('assets.index') }}">{{ $debt->asset->name }}</a></div>
                                    @endif
                                    {{-- Between the last two balances the reader reported, against the
                                         minimums alone. Muted and uncoloured on purpose: a fact, never a
                                         grade. See App\Support\DebtProgress. --}}
                                    @if ($progress->has($debt->id))
                                        <div class="small text-muted">{{ $progress->get($debt->id)->text() }}</div>
                                    @endif
                                </td>
                                <td class="text-end" data-sort-value="{{ \App\Support\Money::plain($debt->balance) }}">
                                    <x-money :amount="$debt->balance" />
                                    @if ($debt->balance_target !== null)
                                        <div class="small text-muted">target <x-money :amount="$debt->balance_target" /></div>
                                    @endif
                                    {{-- Beside the balance rather than beside the payment, because
                                         this is a figure that moves the balance rather than one that
                                         pays it. Zero is a real answer here and says so ("frozen"):
                                         it is the user having declared they have stopped using the
                                         card, which is worth seeing, and is different from the card
                                         simply not being modeled — that renders nothing at all. --}}
                                    @if ($debt->chargesOngoing())
                                        <div class="small text-warning-emphasis">
                                            +<x-money :amount="$debt->monthlyCharge()" />/mo charged
                                        </div>
                                    @elseif ($debt->charge_derivation !== null)
                                        <div class="small text-muted">frozen — no new charges</div>
                                    @endif
                                </td>
                                <td class="text-end d-none d-sm-table-cell" data-sort-value="{{ (float) $debt->apr_pct }}">
                                    {{ rtrim(rtrim($debt->apr_pct, '0'), '.') }}%
                                    @if ($debt->hasPromo())
                                        <div class="small {{ $debt->promoExpired() ? 'text-danger' : 'text-muted' }}">
                                            {{ rtrim(rtrim($debt->promo_apr_pct, '0'), '.') }}% promo
                                            {{ $debt->promoExpired() ? 'expired' : 'until' }}
                                            {{ $debt->promo_ends_on->format('M j, Y') }}
                                        </div>
                                        @if ($debt->deferred_interest)
                                            <div class="small text-warning-emphasis">interest deferred, not waived</div>
                                        @endif
                                    @endif
                                </td>
                                <td class="text-end d-none d-sm-table-cell" data-sort-value="{{ \App\Support\Money::plain($debt->minimum_payment) }}">
                                    <x-money :amount="$debt->minimum_payment" />
                                    @if ($debt->regular_payment_only)
                                        <div class="small text-muted">regular payment only</div>
                                    @endif
                                    @if ($debt->pay_by_date !== null)
                                        <div class="small text-muted">pay by {{ $debt->pay_by_date->format('M j, Y') }}</div>
                                    @endif
                                </td>
                                <td class="text-end">
                                    {{-- The forecast's *working*, not its result. The modal re-renders
                                         the stored basis and percentage rather than a fresh reading,
                                         which is what makes re-saving an untouched form write the same
                                         figure — see the charge-basis rule in docs/debt-rules.md. --}}
                                    @php($chargeDerivation = $debt->chargeDerivation())
                                    {{-- Paid off leads, for the reason Finish does on a goal
                                         card: it is the affirmative ending and Remove is the
                                         destructive one. It collapses to an icon at the same
                                         breakpoint as its neighbours — this is the tightest
                                         actions cell in the app. --}}
                                    <button type="button" class="btn btn-sm btn-outline-success"
                                            data-bs-toggle="modal" data-bs-target="#debtCloseoutModal"
                                            data-debt-id="{{ $debt->id }}"
                                            data-debt-name="{{ $debt->name }}"
                                            data-debt-owed="{{ \App\Support\Money::plain($debt->balance) }}"
                                            @if ($debt->asset)
                                                data-debt-asset-note="{{ \App\Support\ViewPreference::get('dashboard.net_worth_assets')
                                                    ? $debt->asset->name.' ('.Number::currency((float) $debt->asset->value, precision: 0).') stays in your net worth. Paying off the loan does not change what it is worth.'
                                                    : $debt->asset->name.' stays on your Assets page.' }}"
                                            @endif
                                            @if ($arrival?->opens($debt->id, 'closeout'))
                                                data-guidance-arrival="closeout"
                                            @endif
                                            aria-label="Mark {{ $debt->name }} paid off" title="Paid off"
                                    ><span class="d-none d-md-inline">Paid off</span><x-icon-check class="d-md-none" /></button>
                                    <button type="button" class="btn btn-sm btn-outline-primary"
                                            data-bs-toggle="modal" data-bs-target="#debtModal"
                                            data-mode="edit"
                                            data-id="{{ $debt->id }}"
                                            data-name="{{ $debt->name }}"
                                            data-category="{{ $debt->category_id }}"
                                            data-account="{{ $debt->account_id }}"
                                            data-asset="{{ $debt->asset_id }}"
                                            data-balance="{{ $debt->balance }}"
                                            data-apr="{{ $debt->apr_pct }}"
                                            data-promo-apr="{{ $debt->promo_apr_pct }}"
                                            data-promo-ends="{{ $debt->promo_ends_on?->toDateString() }}"
                                            data-deferred="{{ $debt->deferred_interest ? 1 : 0 }}"
                                            data-minimum="{{ $debt->minimum_payment }}"
                                            data-regular-only="{{ $debt->regular_payment_only ? 1 : 0 }}"
                                            data-balance-target="{{ $debt->balance_target }}"
                                            data-charge-basis="{{ $chargeDerivation->basis ?: '' }}"
                                            data-charge-pct="{{ $chargeDerivation->pct }}"
                                            data-charge-stat="{{ $chargeDerivation->stat->value }}"
                                            data-pay-by="{{ $debt->pay_by_date?->toDateString() }}"
                                            @if ($arrival?->opens($debt->id, 'charges'))
                                                data-guidance-arrival="charges"
                                            @endif
                                            @if ($arrival?->opens($debt->id, 'asset'))
                                                data-guidance-arrival="asset"
                                            @endif
                                            aria-label="Edit {{ $debt->name }}" title="Edit"
                                    ><span class="d-none d-md-inline">Edit</span><x-icon-pencil class="d-md-none" /></button>
                                    <form class="d-inline" method="post" action="{{ route('debts.destroy', $debt) }}"
                                          data-confirm="Remove this debt?">
                                        @csrf @method('DELETE')
                                        <button type="submit" class="btn btn-sm btn-outline-danger"
                                                aria-label="Remove {{ $debt->name }}" title="Remove"
                                        ><span class="d-none d-md-inline">Remove</span><x-icon-trash class="d-md-none" /></button>
                                    </form>
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @endif
    </div>
</div>

{{-- What the budget says about the debts, when any of them names a category.

     Every figure about *funding* here comes from $capacity rather than from
     arithmetic of its own, because the Overview's payment axis bands its chart
     from the same object. When this card computed its own reach it stopped at
     the debt-budget tier and said "$250.00/mo is available as extra" on a page
     one tab away from a chart reading "Uses unallocated income — $800 to
     $6,000" for the same budget. Two answers to one question, and the chart's
     was the right one.

     $capacity, $settings and $comparison are all in this view's context already
     (BuildsDebtContext), and $reconciliation is non-null only when a debt names
     a category — which implies debts exist, which implies the other three do. --}}
@if ($reconciliation)
    <div class="card mb-4">
        <div class="card-header">Budgeted for debt</div>
        <div class="card-body">
            @if ($reconciliation['budgeted'] <= 0)
                {{-- Distinct from a budget that is merely short: these
                     categories carry no amount for this year at all, which is
                     why the capacity treats the tier as missing rather than as
                     a $0 one. Saying "does not cover the minimums" here would
                     send the reader looking for a number that is not there.

                     Worded by App\Enums\FundingGap rather than by this file.
                     Both states that reach here — linked with no budget at all,
                     and linked to a category carrying nothing — need different
                     sentences and different fixes, and the copy written inline
                     here gave them the same one. --}}
                <x-funding-gap :gap="$capacity?->fundingGap()" :year="$reconciliation['year']" />
                <p class="mb-2">Minimums total
                    <strong><x-money :amount="$reconciliation['minimums']" /></strong>.</p>
            @else
                @php($lines = count($reconciliation['categories']))
                <p class="mb-2">
                    You budget <strong><x-money :amount="$reconciliation['budgeted']" />/mo</strong>
                    across {{ $lines }} {{ Str::plural('category', $lines) }}
                    linked to your debts. Minimums total
                    <strong><x-money :amount="$reconciliation['minimums']" /></strong>.
                    @if ($reconciliation['surplus'] > 0)
                        <strong class="text-success"><x-money :amount="$reconciliation['surplus']" />/mo is
                            available as extra.</strong>
                        {{-- The third tier, and the reason this card and the
                             Overview's chart now agree: fundedCeiling() is the
                             same figure the "Uses unallocated income" band is
                             drawn to. `unallocated` is deliberately raw and can
                             be negative (an over-budgeted year), hence the > 0
                             test rather than a bare null check. --}}
                        @if ($capacity && ! $capacity->blind() && $capacity->unallocated > 0)
                            On top of that,
                            <strong><x-money :amount="$capacity->unallocated" />/mo</strong> of your
                            income is not budgeted anywhere, so you could put up to
                            <strong><x-money :amount="$capacity->fundedCeiling()" />/mo</strong>
                            toward these without touching savings.
                        @endif
                    @elseif ($reconciliation['shortfall'] <= 0)
                        {{-- Neither short nor spare. The shortfall branch used
                             to take this and warn of being "$0.00/mo short". --}}
                        <strong>That covers them exactly.</strong>
                        @if ($capacity && ! $capacity->blind() && $capacity->unallocated > 0)
                            <strong><x-money :amount="$capacity->unallocated" />/mo</strong> of your
                            income is not budgeted anywhere, so you could put up to
                            <strong><x-money :amount="$capacity->fundedCeiling()" />/mo</strong>
                            toward these without touching savings.
                        @endif
                    @else
                        <strong class="text-warning-emphasis">That is
                            <x-money :amount="$reconciliation['shortfall']" />/mo short</strong>
                        {{-- PaymentCapacityService::for() has already netted this
                             shortfall out of `unallocated` (uncoveredMinimums),
                             so what is left there answers exactly "is there
                             unbudgeted income still covering this". This
                             sentence used to assert the first half without ever
                             asking the second, which on an over-budgeted year
                             claimed income that is not there. --}}
                        @if ($capacity?->unallocated === null)
                            — the difference comes out of income you have not budgeted anywhere.
                        @elseif ($capacity->unallocated >= 0)
                            — the difference comes out of income you have not budgeted anywhere,
                            which leaves <strong><x-money :amount="$capacity->unallocated" />/mo</strong>
                            of that spare.
                        @else
                            — and your budget has no unbudgeted income left to cover it: it is
                            already over-committed by
                            <strong><x-money :amount="abs($capacity->unallocated)" />/mo</strong>,
                            so this is beyond what your budget can fund.
                        @endif
                    @endif
                </p>
            @endif

            {{-- The per-line half, and the only place a reader can see how one
                 category divides between several debts. The totals above are the
                 sum of these rows and read as arithmetic nobody can check
                 otherwise: a "Credit Cards" line paying three cards is short by
                 the third card's minimum with no row saying which line moved. --}}
            <div class="table-responsive">
                <table class="table table-sm align-middle mb-2">
                    <thead>
                        <tr>
                            <th scope="col">Category</th>
                            <th scope="col" class="d-none d-sm-table-cell">Pays</th>
                            <th scope="col" class="text-end">Budgeted</th>
                            <th scope="col" class="text-end">Minimums</th>
                            <th scope="col" class="text-end d-none d-sm-table-cell">Left over</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($reconciliation['categories'] as $line)
                            <tr>
                                <th scope="row" class="fw-normal">{{ $line['name'] }}</th>
                                <td class="small text-muted d-none d-sm-table-cell">{{ implode(', ', $line['debts']) }}</td>
                                <td class="text-end"><x-money :amount="$line['monthly']" />
                                    @if ($line['beyond'] > 0)
                                        <div class="small text-muted">plus <x-money :amount="$line['beyond']" /> beyond the payment</div>
                                    @endif
                                </td>
                                <td class="text-end"><x-money :amount="$line['minimums']" /></td>
                                <td class="text-end d-none d-sm-table-cell {{ $line['headroom'] < 0 ? 'text-warning-emphasis' : '' }}">
                                    <x-money :amount="$line['headroom']" />
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
            @php($committedTotal = (float) $comparison['baseline']['committed_total'])
            @php($currentPool = $settings->effectivePool($committedTotal))
            @if ($reconciliation['actual'] !== null)
                {{-- Against the course only when every debt draws on a linked line:
                     the actual covers those debts alone, the course pays them all. --}}
                @php($versusCourse = $reconciliation['covers_all'] && abs($reconciliation['actual'] - $currentPool) >= App\Services\DebtBudgetReconciler::MIN_MEANINGFUL_SURPLUS)
                <p class="small text-muted mb-2">You have actually been paying about
                    <x-money :amount="$reconciliation['actual']" />/mo across those categories in the months you have tracked this year{{ $versusCourse ? ',' : '.' }}
                    @if ($versusCourse)
                        against the <x-money :amount="$currentPool" />/mo your course plans.
                    @endif
                </p>
            @endif

            {{-- What the current course actually spends, and whether adopting
                 the budget would change it.

                 The state line renders on *every* branch, including the ones
                 with no button, and that is the part that matters. This card is
                 where DebtBudgetSurplusRule's "Put it in the plan" CTA lands,
                 and that rule approximates the floor with the linked minimums
                 because a guidance rule cannot afford to run the projector — so
                 the two can disagree at the margin. With the figure always on
                 screen, following the nudge lands on a card that explains
                 itself rather than on a card with nothing on it.

                 The button was commented out for a release because it did none
                 of this: it asked for an action even when the course already
                 satisfied the ask, never said what the current allocation was,
                 and overwrote a figure the user may have chosen deliberately
                 with what amounts to a default. It now appears only when there
                 is a real gap, and names both figures rather than confirming —
                 nothing here touches a debt, and the Overview field retypes in
                 one go (the confirm-modal pattern is reserved for writes that
                 change the debts themselves). --}}
            {{-- Floored at committedTotal so a pay-by date already pushing a
                 debt above its minimum is never under-committed. --}}
            {{-- Less what goes to loans kept to their regular payment, which the
                 monthly amount does not include. --}}
            @php($budgetedPool = round(max($reconciliation['budgeted'] - $reconciliation['kept'], $committedTotal), 2))
            @php($poolGap = round($budgetedPool - $currentPool, 2))
            <p class="mb-2">
                Your current course puts
                <strong><a href="{{ route('debt-advisor') }}"><x-money :amount="$currentPool" />/mo</a></strong>
                toward {{ $reconciliation['kept'] > 0 ? 'the debts you\'re paying down' : 'these debts' }}.
                @if ($poolGap >= App\Services\DebtBudgetReconciler::MIN_MEANINGFUL_SURPLUS)
                    <strong class="text-success"><x-money :amount="$poolGap" />/mo of what you budget
                        for debt is not in it.</strong>
                @elseif ($poolGap <= -App\Services\DebtBudgetReconciler::MIN_MEANINGFUL_SURPLUS)
                    {{-- Deliberately no button in this direction: lowering a
                         figure the user typed on purpose, to one this page
                         derived, is the destructive case. Say where the
                         difference comes from instead, in the payment axis's
                         own words for that tier. --}}
                    That is <strong><x-money :amount="abs($poolGap)" />/mo</strong> more than you budget
                    for them, out of income you have not budgeted anywhere.
                @else
                    That is what you budget for them.
                @endif
            </p>
            @if ($poolGap >= App\Services\DebtBudgetReconciler::MIN_MEANINGFUL_SURPLUS)
                {{-- Posts to monthly_pool, not extra_payment (retired 2026-08-20). --}}
                <form method="post" action="{{ route('debt-advisor.settings') }}">
                    @csrf
                    @method('PUT')
                    <input type="hidden" name="monthly_pool" value="{{ $budgetedPool }}">
                    <button type="submit" class="btn btn-sm btn-primary btn-wrap">Raise it to your
                        <x-money :amount="$budgetedPool" />/mo budget</button>
                    <p class="form-text mt-2 mb-0">Replaces the <x-money :amount="$currentPool" />/mo
                        <strong>Monthly amount for debt</strong> on the Overview. Your debts, budget and
                        plans are not touched.</p>
                </form>
            @endif
        </div>
    </div>
@endif

    @if (! empty($promoRelief))
        @php($reliefTotal = round(collect($promoRelief)->sum('delta'), 2))
        <div class="alert alert-info">
            @foreach ($promoRelief as $row)
                The promotional rate on <strong>{{ $row['name'] }}</strong> lowers its required pay-by payment by
                <strong><x-money :amount="$row['delta']" />/mo</strong>
                (from <x-money :amount="$row['without_promo']" /> to <x-money :amount="$row['committed']" />).
            @endforeach
            An extra-based plan spends that much less each month, so other debts pay off later and total
            interest rises. Setting a <strong>monthly amount</strong> on a plan instead of an extra payment
            fixes this outright — the freed money stays in the plan.
        </div>
    @endif

    {{-- The instruction, and the last thing on the page: which debt to pay
         first. Avalanche and snowball used to be a field on two forms, which
         asked the reader to settle an optimization question before they had
         seen a single number. Every projection runs avalanche now, so this is
         the one place the two orders still meet — as the *reason* for the order
         above, never as a choice to make. --}}
    @if ($strategies && ! $strategies['avalanche']['only_kept'] && ! $strategies['avalanche']['never_pays_off'] && ! $strategies['snowball']['never_pays_off'])
        @php($a = $strategies['avalanche'])
        @php($s = $strategies['snowball'])
        @php($scope = $settings->scope())
        @php($limit = App\Support\Rate::plain($settings->highInterestApr()))
        {{-- One debt has no order: both strategies are the same projection, so
             the card shows it once and drops the comparison and its reason. --}}
        @php($oneDebt = $debts->reject(fn ($d) => $d->regular_payment_only)->count() === 1 && $strategies['avalanche']['kept'] === [])
        @php($orders = $oneDebt ? ['Your payoff plan' => $a] : ['Your payoff order' => $a, 'The alternative' => $s])
        <div class="card mb-4" id="payoff-plan">
            <div class="card-header section-head">
                {{ $oneDebt ? 'How to pay this off' : 'How to pay these off' }}
                <x-explain-link key="debt.payoff-order" collapse="sm" />
            </div>
            <div class="card-body">
            @unless ($oneDebt)
            <p class="text-muted">Pay every debt its minimum each month, then put everything left over against
                whichever is top of this list. When it clears,
                @if ($scope === App\Enums\RolloverScope::All)
                    its payment moves down to the next one.
                @elseif ($scope === App\Enums\RolloverScope::HighInterest)
                    its payment moves down to the next one that charges {{ $limit }} or more. Cheaper debts keep
                    their regular payment, and what is left over is yours to save.
                @else
                    your monthly outlay drops by its payment.
                @endif
            </p>
            @if ($debts->contains(fn ($d) => $d->hasPromo() && ! $d->promoExpired()))
                <p class="text-muted">A card on a promotional rate also has a date to beat, so it can sit above a debt
                    with a higher rate. <a class="text-nowrap" href="{{ route('debt-advisor') }}#promo-deadlines">See the deadlines</a></p>
            @endif
            @endunless
    
            <div @class(['row row-cols-1 g-3 mb-2', 'row-cols-md-2' => ! $oneDebt])>
                @foreach ($orders as $label => $result)
                    <div class="col">
                        <div @class(['card h-100', 'border-primary' => $label !== 'The alternative'])>
                            <div class="card-header fw-bold">{{ $label }}
                                @unless ($oneDebt)
                                    <span class="text-muted fw-normal">
                                        ({{ $label === 'Your payoff order' ? 'highest rate first' : 'smallest balance first' }})</span>
                                @endunless
                            </div>
                            <div class="card-body">
                                <p class="mb-1"><x-debt-free-label :held="$result['held_balance']" :kept="$result['kept'] !== []" />: <strong>{{ $result['debt_free_date'] }}</strong>
                                    ({{ intdiv($result['months'], 12) }}y {{ $result['months'] % 12 }}m)
                                    @if ($result['held_balance'] > 0)
                                        — <x-money :amount="$result['held_balance']" /> still owed
                                    @endif</p>
                                <p class="mb-3">Total interest: <strong><x-money :amount="$result['total_interest']" /></strong></p>
                                {{-- In the order the extra goes, not the order the
                                     debts finish: the sentence above tells the
                                     reader to pay the top one first, and on
                                     minimums alone a small low-rate loan can
                                     clear before the card the extra is going to.
                                     Each line still carries its own date, so the
                                     dates need not run in order. --}}
                                <ol @class(['mb-0', 'list-unstyled' => $oneDebt]) data-payoff-order>
                                    @foreach (\App\Services\DebtPayoffCalculator::ranked($result) as $payoff)
                                        <li>{{ $payoff['name'] }} — pay <strong><x-money :amount="$payoff['monthly_payment']" /></strong>/mo —
                                            @if ($payoff['target'] > 0)
                                                reaches its <x-money :amount="$payoff['target']" /> target
                                            @else
                                                paid off
                                            @endif
                                            {{ $payoff['date'] }}</li>
                                    @endforeach
                                </ol>
                                @unless ($oneDebt)
                                <p class="small text-muted mt-2 mb-0">
                                    @if ($scope === App\Enums\RolloverScope::All)
                                        Payments shown are this month's plan; when a debt is finished, its payment rolls
                                        into the highest one on the list that is still open, so the total monthly
                                        commitment stays the same until everything is paid off.
                                    @elseif ($scope === App\Enums\RolloverScope::HighInterest)
                                        Payments shown are this month's plan; when a debt is finished, its payment rolls
                                        into the highest one still open at {{ $limit }} or more. Once none is, your monthly
                                        outlay drops.
                                    @else
                                        Payments shown are this month's plan; when a debt is finished, its payment leaves
                                        the plan and your monthly outlay drops.
                                    @endif
                                    @if ($label === 'Your payoff order' && $debts->contains(fn ($d) => $d->hasPromo() && ! $d->promoExpired()))
                                        The order is this month's too: when a promotional rate ends, that debt moves
                                        up to wherever its new rate places it.
                                    @endif
                                </p>
                                @endunless
                            </div>
                        </div>
                    </div>
                @endforeach
            </div>
    
            @unless ($oneDebt)
            <p class="text-muted mb-4">
                @if ($strategies['interest_saved_by_avalanche'] > 0)
                    <strong>Why this order:</strong> paying the highest rate first costs
                    <strong><x-money :amount="$strategies['interest_saved_by_avalanche']" /></strong> less
                    @if ($strategies['months_saved_by_avalanche'] > 0)
                        and finishes {{ $strategies['months_saved_by_avalanche'] }}
                        {{ Str::plural('month', $strategies['months_saved_by_avalanche']) }} sooner
                    @endif
                    than clearing the smallest balance first.
                @else
                    <strong>Why this order:</strong> the two orders cost about the same for these debts, so the
                    plan follows the highest rate — which is the one that cannot cost more.
                @endif
            </p>
            @endunless
    
            {{-- The comparison above is the summary; this is its hundred-row
                 detail, collapsed the way the budget report's year-by-year table
                 is. Trigger ships .collapsed alongside aria-expanded="false" so
                 .collapse-toggle's CSS label switch works with no listener.

                 The zoom control lives here rather than inside each schedule
                 below: both schedules share the one `finuoso-grid-zoom` level
                 already (see the grid zoom rule), so two toolbars — one per
                 side-by-side card — only ever moved in lockstep and doubled
                 the control for no reason. One picker, next to the toggle it
                 governs the visibility of. --}}
            <div class="d-flex justify-content-center align-items-center gap-2 mb-3">
                <button class="btn btn-sm btn-outline-secondary collapse-toggle collapsed" type="button"
                        data-bs-toggle="collapse" data-bs-target="#paymentDetail"
                        aria-expanded="false" aria-controls="paymentDetail">
                    <span class="when-collapsed">Show payment detail</span>
                    <span class="when-expanded">Hide payment detail</span>
                </button>
                <x-grid-zoom />
            </div>
            <div class="collapse mb-4" id="paymentDetail">
                <div @class(['row row-cols-1 g-3', 'row-cols-xl-2' => ! $oneDebt])>
                    @foreach ($orders as $label => $result)
                        <div class="col">
                            <div class="card h-100">
                                <div class="card-header fw-bold">{{ $label }} monthly payments</div>
                                <div class="card-body">
                                    @include('debts.partials._schedule', ['result' => $result, 'debts' => $debts])
                                </div>
                            </div>
                        </div>
                    @endforeach
                </div>
                {{-- Bold marks a payment that stepped up, and *why* it stepped up
                     depends on the rollover toggle — so this legend has to branch
                     with it. With rolling off a finished debt's payment is reserved
                     out of the pool for good (DebtPayoffCalculator's `$reserved`),
                     so nothing of it ever reaches the next debt; what can still
                     step up is the extra on top of the minimums moving down the
                     list, or a promo rate ending and raising what the debt
                     requires. Saying "a finished debt's payment rolling in" there
                     describes a plan the reader has switched off. --}}
                <p class="small text-muted text-center mt-2 mb-0">A bold payment increased from the month before —
                    @if ($oneDebt)
                        that's what the debt requires going up, such as when a promotional rate ends.
                    @elseif ($scope !== App\Enums\RolloverScope::None)
                        that's a finished debt's payment rolling in.
                    @else
                        with rolling off that's the extra moving down the list, or a promotional rate ending.
                    @endif
                    A blank cell means the debt is paid off.</p>
                <p class="small text-muted text-center mb-0">This schedule assumes no new charges beyond what's
                    already modeled for each debt — a purchase it doesn't already account for raises the balance,
                    and what it takes to pay it off, past what's shown here.</p>
            </div>
            </div>
        </div>
    @endif

                        
@if ($finished->isNotEmpty())
    {{-- Paid off: out of every projection, still on the page. Collapsed, with
         the `collapsed` class shipped alongside aria-expanded="false" — the
         follow-ups done-list records why the pair must not drift apart. --}}
    <div class="mt-5">
        <button class="btn btn-sm btn-outline-secondary collapse-toggle collapsed" type="button"
                data-bs-toggle="collapse" data-bs-target="#finishedDebts"
                aria-expanded="false" aria-controls="finishedDebts">
            <span class="when-collapsed">Show paid off ({{ $finished->count() }})</span>
            <span class="when-expanded">Hide paid off</span>
        </button>

        <div class="collapse mt-3" id="finishedDebts">
            <ul class="list-group">
                @foreach ($finished as $debt)
                    <li class="list-group-item d-flex justify-content-between align-items-center flex-wrap gap-2">
                        <span>
                            <strong>{{ $debt->name }}</strong>
                            <span class="text-body-secondary small">
                                &mdash; paid off {{ App\Support\UserClock::local($debt->closed_at)->format('M j, Y') }}
                                @if ((float) $debt->closed_balance > 0)
                                    &middot; <x-money :amount="$debt->closed_balance" /> cleared
                                @endif
                            </span>
                        </span>
                        <span class="d-flex gap-2">
                            <form method="post" action="{{ route('debts.reopen', $debt) }}">
                                @csrf @method('DELETE')
                                <button type="submit" class="btn btn-sm btn-outline-secondary">Reopen</button>
                            </form>
                            <form method="post" action="{{ route('debts.destroy', $debt) }}"
                                  data-confirm="Remove this debt? Its record goes with it.">
                                @csrf @method('DELETE')
                                <button type="submit" class="btn btn-sm btn-outline-danger">Remove</button>
                            </form>
                        </span>
                    </li>
                @endforeach
            </ul>
        </div>
    </div>
@endif

@include('debts.partials._debt-modal')
@include('debts.partials._closeout-modal')
@endsection
