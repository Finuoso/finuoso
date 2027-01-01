@extends('layouts.app')

@section('title', 'Finuoso: Debt Advisor')

@section('main-class', 'container-fluid container-cards')

@section('content')
@include('debts.partials._header')

@if ($debts->isEmpty())
    <div class="card">
        <div class="card-body text-center">
            <p class="mb-3">No debts entered yet — add one and the advisor will project your payoff,
                compare plans for paying it off sooner, and tell you whether that balance-transfer
                offer is worth taking.</p>
            <a href="{{ route('debt-advisor.debts') }}" class="btn btn-primary">Add your first debt</a>
        </div>
    </div>
@else
    {{-- The current course is the only thing this page reports on. A plan is a
         proposal until it is applied, and once it is applied its moves are in
         these debts — so there is no second "in force" answer to pick between,
         and the comparison table below is where plans are judged. --}}
    @php($course = $comparison['baseline'])

    <div class="card mb-4">
        <div class="card-header">Your current course</div>
        <div class="card-body">
            @if ($course['never_pays_off'])
                <p class="mb-2" data-total-owed>You owe <strong><x-money :amount="$owed['total']" /></strong>
                    across {{ $owed['count'] }} {{ Str::plural('debt', $owed['count']) }}.</p>
                <p class="text-danger fw-bold mb-1">These debts are never paid off at this rate.</p>
                @if ($course['monthly_increase_needed'])
                    {{-- The suggested fix is monthly_total (whatever's
                         actually committed today, extra-over-minimums or an
                         explicit pool) plus the increase the sentence names —
                         the absolute figure that would just barely outpace
                         interest, not the bare delta. Posted through a
                         detached form referenced by the button's `form`
                         attribute rather than wrapping it, since a <form> is
                         not valid content inside a <p> and would drop the
                         link onto its own line. Same hidden-field shape as
                         the payment-axis card's "Set as my monthly amount". --}}
                    @php($fixValue = round($course['monthly_total'] + $course['monthly_increase_needed'], 2))
                    <form id="fixInterestForm" method="post" action="{{ route('debt-advisor.settings') }}" class="d-none">
                        @csrf
                        @method('PUT')
                        <input type="hidden" name="monthly_pool" value="{{ $fixValue }}">
                    </form>
                    <p class="mb-0">Payments must rise by at least
                        <strong><x-money :amount="$course['monthly_increase_needed']" /></strong>/mo
                        {{-- One interpolation rather than an @if block: a Blade
                             conditional puts a newline and its indentation
                             between "outpace" and "the interest", which reads
                             the same on screen and is not the same string —
                             DebtAdvisorTest asserts on that phrase. --}}
                        just to outpace {{ $course['charge_reduction_needed']
                            ? 'the interest and what you keep charging'
                            : 'the interest' }}.
                        @unless ($course['only_kept'])
                        <button type="submit" form="fixInterestForm" class="btn btn-link p-0 align-baseline">Fix this</button>
                        @endunless
                    </p>
                    {{-- The second lever, and usually the one the reader
                         actually controls. Rendered as a sentence with no
                         button, unlike the payment above: cutting spending is
                         not something this app can commit on the user's behalf,
                         and a control that only *recorded* the intention would
                         be a plan to spend less rather than spending less. The
                         copy says "or" — the two levers substitute, and the
                         calculator caps this figure at what is actually being
                         charged, so when cutting it all is still not enough the
                         sentence asks for both rather than promising a fix. --}}
                    @if ($course['charge_reduction_needed'])
                        <p class="mb-0">Or cut
                            <strong><x-money :amount="$course['charge_reduction_needed']" /></strong>/mo
                            of new charges on these cards@if ($course['charge_reduction_needed'] + 0.005 < $course['monthly_increase_needed'])
                                — which on its own won't be enough, so it would take some of both@endif.
                        </p>
                    @endif
                @endif
            @else
                {{-- Fees and Total cost dropped from this row: the current
                     course is project(null, ...) — no plan, so no actions, so
                     `fees` is structurally always 0 and `total_cost` is
                     structurally always identical to `total_interest` (see
                     DebtPlanProjector::project()). Neither is dead in the
                     comparison table below, where a plan's transfer or
                     consolidation-loan action can carry a real fee — only
                     here, where there is never a plan to carry one. --}}
                <div class="row text-center g-3">
                    <div class="col-6 col-md-3" data-total-owed>
                        <div class="text-muted small">Total owed</div>
                        <div class="fs-4 fw-bold course-figure"><x-money :amount="$owed['total']" /></div>
                        <div class="small text-muted">across {{ $owed['count'] }} {{ Str::plural('debt', $owed['count']) }}</div>
                    </div>
                    <div class="col-6 col-md-3">
                        <div class="text-muted small">Total payment(s)</div>
                        <div class="fs-4 fw-bold course-figure"><x-money :amount="$course['monthly_total'] + $course['kept_monthly']" /></div>
                        <div class="small text-muted">per month</div>
                    </div>
                    <div class="col-6 col-md-3">
                        <div class="text-muted small"><x-debt-free-label :held="$course['held_balance']" :kept="$course['leaves_loans']" /></div>
                        <div class="fs-4 fw-bold course-figure">{{ $course['debt_free_date'] }}</div>
                        <div class="small text-muted">{{ intdiv($course['months'], 12) }}y {{ $course['months'] % 12 }}m</div>
                        @if ($course['held_balance'] > 0)
                            <div class="small text-muted"><x-money :amount="$course['held_balance']" /> still owed</div>
                        @endif
                    </div>
                    <div class="col-6 col-md-3">
                        <div class="text-muted small">Interest</div>
                        <div class="fs-4 fw-bold course-figure"><x-money :amount="$course['total_interest']" /></div>
                        <div class="small text-muted">{{ $course['leaves_loans'] ? 'Left to pay on those' : 'Left to pay' }}</div>
                    </div>
                </div>
                {{-- The date above is about the debts being paid down. These
                     run on their own schedule, whatever the rest do. --}}
                @if ($course['leaves_loans'])
                    <p class="text-center text-muted mt-3 mb-0" data-kept-loans>
                        On their regular payment:
                        @foreach ($course['kept'] as $loan)
                            <span class="text-nowrap"><strong>{{ $loan['name'] }}</strong>
                                {{ $loan['never_pays_off'] ? 'never ends at this payment' : 'until '.$loan['date'] }}{{ $loop->last ? '.' : ',' }}</span>
                        @endforeach
                    </p>
                @endif
                {{-- The next step, in one line. The payoff order and the reason
                     for it are the Debts tab's closing advice and stay there
                     (the debt tabs rule); this only names where the extra goes
                     this month, read off this very projection's `focus` — the
                     avalanche ranking the engine pays in, not `payoffs`, which
                     is the order the debts *finish* in and can put a small
                     low-rate loan first. An instruction, never a choice: the
                     other order is not mentioned here. Absent with one debt,
                     where there is no order to speak of, and on a course that
                     never converges, where "Fix this" is the next step. --}}
                @if (count($course['focus']) > 1)
                    <p class="text-center mt-3 mb-0" data-next-step>
                        {{-- `extra_to` rather than `focus`: under "High-interest
                             debts only" the next debt down may be one this
                             course never sends an extra dollar to. --}}
                        @if ($course['extra_to'] === [])
                            None of these charge {{ App\Support\Rate::plain($course['gate']) }} or more, so each gets its
                            regular payment and anything extra is yours to save.
                        @elseif (count($course['extra_to']) === 1)
                            Put anything extra toward <strong>{{ $course['extra_to'][0] }}</strong>.
                            The rest get their regular payment.
                        @else
                            Put anything extra toward <strong>{{ $course['extra_to'][0] }}</strong>,
                            then <strong>{{ $course['extra_to'][1] }}</strong>.
                        @endif
                        <a class="text-nowrap" href="{{ route('debt-advisor.debts') }}#payoff-plan">Payoff order &rarr;</a>
                    </p>
                @endif
            @endif
        </div>
    </div>

    @include('debts.partials._history', ['history' => $history])

    <div class="card mb-4">
        <div class="card-header">Your monthly payments</div>
        <div class="card-body">
            <div class="row g-4">
                <div class="col-12 col-lg-6">
                    {{-- What each debt actually costs, in the order they'll
                         clear — the same per-debt shape "Your payoff order"
                         renders further down, but unconditional: that
                         section is hidden whenever either strategy never
                         finishes, so this is the one place a per-debt
                         number is guaranteed to be on screen without
                         scrolling. --}}
                    @php($hasLinkedDebt = $debts->contains(fn ($d) => $d->account_id !== null))
                    @if ($hasLinkedDebt)
                        <p class="small text-muted mt-3 mb-0">
                            Payments shown are for next month. A debt linked to an account can
                            change before then — for example, a new charge raising its balance.
                        </p>
                    @endif

                    <table class="table table-striped table-sm {{ $hasLinkedDebt ? 'mt-2' : 'mt-3' }} mb-0">
                        <thead>
                            <tr>
                                <th>Debt</th>
                                <th>Payment</th>
                                <th class="d-none d-sm-table-cell">Pay Until</th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach ($course['payoffs'] as $payoff)
                                <tr>
                                    <td>{{ $payoff['name'] }}</td>
                                    <td><strong><x-money :amount="$payoff['monthly_payment']" /></strong>/mo</td>
                                    <td class="d-none d-sm-table-cell">
                                        {{ $payoff['date'] }}
                                        @if ($payoff['target'] > 0)
                                            <div class="small text-muted">reaches <x-money :amount="$payoff['target']" /> target</div>
                                        @endif
                                    </td>
                                </tr>
                            @endforeach
                            @foreach ($course['kept'] as $loan)
                                <tr data-kept-row>
                                    <td>{{ $loan['name'] }}
                                        <div class="small text-muted">regular payment only</div></td>
                                    <td><strong><x-money :amount="$loan['monthly_payment']" /></strong>/mo</td>
                                    <td class="d-none d-sm-table-cell">
                                        @if ($loan['never_pays_off'])
                                            <span class="text-danger">Never</span>
                                        @else
                                            {{ $loan['date'] }}
                                        @endif
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                        @php($minimumsTotal = round($debts->reject(fn ($d) => $d->regular_payment_only)->sum(fn ($d) => (float) $d->minimum_payment), 2))
                    {{-- The two ways the commitment can exceed the minimums, kept
                         separate rather than lumped into one "pay-by dates and
                         extra" phrase: a pay-by requirement is the debts' own
                         demand (committed_total over minimumsTotal), while
                         reaching the monthly target is the reader's own choice
                         (monthly_total over committed_total, i.e. a "Monthly
                         amount for debt" set above what's actually required). --}}
                    @php($payByExtra = round(max(0, $course['committed_total'] - $minimumsTotal), 2))
                    @php($targetExtra = round(max(0, $course['monthly_total'] - $course['committed_total']), 2))
                    {{-- Built as one plain string via Number::currency() rather
                         than <x-money> tags interleaved with @if directives: a
                         self-closing component tag run up against a directive
                         with no space between them does not compile, which is
                         why the old sentence used an em-dash instead of a
                         parenthetical closing right after a money amount. A
                         bracketed aside wants no space before its closing
                         bracket either way, and implode() is what gives that for
                         free without fighting Blade's own whitespace. --}}
                    @php($commitmentParts = array_filter([
                        $targetExtra > 0 ? 'plus '.\Illuminate\Support\Number::currency($targetExtra).' to reach monthly target' : null,
                        $payByExtra > 0 ? 'plus '.\Illuminate\Support\Number::currency($payByExtra).' required for pay-by dates' : null,
                    ]))
                        <tfoot>
                            <tr>
                                <td colspan="3" class="text-center text-muted small">
                                    @if ($course['only_kept'])
                                        Total: <strong><x-money :amount="$course['kept_monthly']" /></strong>, all on regular payments
                                    @else
                                    {{ $course['leaves_loans'] ? 'Debts you\'re paying down' : 'Total' }}: <strong><x-money :amount="$course['monthly_total']" /></strong>
                                    @if ($commitmentParts)
                                        ({{ implode(', ', array_merge(['minimums '.\Illuminate\Support\Number::currency($minimumsTotal)], $commitmentParts)) }})
                                    @else
                                        (minimum balance only)
                                    @endif
                                    {{-- The total above is what was set aside, not what
                                         is paid, once the APR limit holds some back. --}}
                                    @if ($course['idle_now'] > 0.5)
                                        <div data-idle>{{ \Illuminate\Support\Number::currency($course['idle_now']) }} of it
                                            has no high-interest debt to go to, so it is yours to save.</div>
                                    @endif
                                    @if ($course['leaves_loans'])
                                        <div>Regular payments on top: <strong><x-money :amount="$course['kept_monthly']" /></strong></div>
                                    @endif
                                    @endif
                                </td>
                            </tr>
                        </tfoot>
                    </table>

                    <p class="text-end small mt-2 mb-0">
                        <a href="{{ route('debt-advisor.debts') }}#payoff-plan">Detail &rarr;</a>
                    </p>
                </div>
                <div class="col-12 col-lg-6">
                    <div class="card h-100">
                        <div class="card-body">
                            @if ($course['only_kept'])
                                <p class="text-muted mb-0">Every debt here is on its regular payment, so there is no
                                    extra to plan. To put more toward one, open it on the
                                    <a href="{{ route('debt-advisor.debts') }}">Debts tab</a> and untick
                                    <em>Keep this debt to its regular payment</em>.</p>
                            @else
                            @include('debts.partials._course-settings', [
                                'settings' => $settings,
                                'committedTotal' => $course['committed_total'],
                                'keptMonthly' => $course['kept_monthly'],
                            ])
                            @endif
                        </div>
                    </div>
                </div>
            </div>

            @includeUnless($course['only_kept'], 'debts.partials._capacity-warning', [
                'capacity' => $capacity,
                'monthly' => $course['monthly_total'],
            ])

            {{-- A sharper fact than the capacity warning above: not "is the
                 whole budget enough" but "is the money specifically set aside
                 for these debts even enough to outpace their interest." Lives
                 here rather than only on the Debts tab's informational card
                 (DebtBudgetReconciler::forUser()), since this is where the
                 plan's other warnings already are.

                 Both this and the shortfall alert below are gated on there
                 being a budget to speak from. The reconciler answers as soon as
                 a debt names a category, so a linked category with no budget
                 row reports $0.00 budgeted — and "even the whole budgeted
                 amount wouldn't stop the balance growing" about $0.00 is the
                 same confident wrong answer capacity->blind() exists to stop.
                 In that state the axis's blind notice is what speaks. --}}
            {{-- Ongoing charges join the interest here for the reason they join
                 it in the calculator's never-pays-off test: a budget that covers
                 the interest and not the spending leaves the balance climbing
                 just the same, and "is this enough?" is a question about the
                 balance rather than about one of its two inputs. The charge
                 clause only appears when there is a charge, so a user modeling
                 none reads exactly the sentence they read before. --}}
            @php($growth = $reconciliation ? $reconciliation['interest'] + $reconciliation['charges'] : 0)
            @if ($reconciliation && $reconciliation['budgeted'] > 0
                    && $growth > $reconciliation['budgeted'] + 0.005)
                <div class="alert alert-warning mt-3 mb-0">
                    <strong>The budget for these debts doesn't cover what they take on.</strong>
                    You budget <x-money :amount="$reconciliation['budgeted']" />/mo across the
                    categories that pay them, but they're growing by about
                    <x-money :amount="$growth" />/mo —
                    <x-money :amount="$reconciliation['interest']" /> in interest@if ($reconciliation['charges'] > 0)
                        and <x-money :amount="$reconciliation['charges']" /> in new charges.
                    Even the whole budgeted amount wouldn't stop the balance from growing.
                </div>
            @endif

            {{-- The other side of the surplus's max(0, ...). A line budgeted
                 under its debts' minimums is the state several debts sharing one
                 category walk into — the budget stays put while the minimums add
                 up — and the surplus alone renders it identically to "no room
                 left". Beside the interest alert because it is the same kind of
                 fact: something about the budget itself, not about a plan. --}}
            @if ($reconciliation && $reconciliation['budgeted'] > 0 && $reconciliation['shortfall'] > 0.005)
                <div class="alert alert-warning mt-3 mb-0">
                    <strong>The categories that pay these debts are budgeted below their minimums.</strong>
                    You budget <x-money :amount="$reconciliation['budgeted']" />/mo across them against
                    <x-money :amount="$reconciliation['minimums']" /> of minimums — a gap of
                    <x-money :amount="$reconciliation['shortfall']" />/mo, which is already coming out of
                    income you have not budgeted anywhere.
                    <a class="text-nowrap" href="{{ route('debt-advisor.debts') }}">See which line is short</a>.
                </div>
            @endif
        </div>
    </div>
            
    @includeWhen($promos !== [], 'debts.partials._promos', ['promos' => $promos, 'course' => $course, 'highRate' => $settings->highInterestApr()])

    {{-- The third answer to "what should I pay?", and the only one that is not
         a property of a single debt. A balance target and a pay-by date
         constrain one debt; how much to put toward the debts at all is a budget
         question, and it was a bare number field in the settings form with
         nothing showing what the number bought. Same engine as the offer
         analyzer's curve.

         Its own card, and not a section inside the current course, because the
         two answer different questions: that card reports where today's
         payments land, this one asks what a payment you are not making yet
         would buy. Folded in under a rule it read as an appendix to the
         course's own figures — and it is the card the reader comes back to,
         which is a poor fit for the bottom of another one. --}}
    @if ($curve)
        <div class="card mb-4">
            <div class="card-header d-flex flex-wrap justify-content-between align-items-center gap-2">
                <span>What would paying more buy me?</span>
                <div class="form-check form-switch mb-0">
                    <input class="form-check-input" type="checkbox" role="switch" id="axisPlans"
                           data-view-pref="debt.axis_plans" data-view-pref-reload
                           @checked(App\Support\ViewPreference::get('debt.axis_plans'))>
                    <label class="form-check-label small" for="axisPlans">Include my plans</label>
                </div>
            </div>
            <div class="card-body">
                {{-- No notice parameters: the funding-gap banner is decided by
                     PaymentCapacity::fundingGap() and worded by
                     App\Enums\FundingGap, so this page and the offer analyzer
                     read one source. See the payment-capacity rule. --}}
                @include('debts.partials._payment-axis', [
                    'curve' => $curve,
                    'selectedPayment' => $curve['points'][$curve['selected']],
                    'impact' => true,
                ])

                {{-- Committing a payment is what makes this a mode rather than a
                     what-if. Same hidden-field mechanism the analyzer's
                     save-as-plan form uses, posted at the settings endpoint so
                     there is one writer for the monthly amount.

                     The button names its own amount and the copy names the
                     field it lands in, because the two are a card apart: a
                     button reading "Set as my monthly amount" says neither which
                     payment it means nor where the payment goes, which is a poor
                     thing to ask someone to press. --}}
                <form method="post" action="{{ route('debt-advisor.settings') }}" class="mt-4">
                    @csrf
                    @method('PUT')
                    <input type="hidden" name="monthly_pool" value="{{ $curve['points'][$curve['selected']] }}"
                           data-curve-payment>
                    {{-- Disabled, and saying so, while the handle sits on the
                         amount already stored: "Raise it to your $750 budget"
                         landed here on a button offering to set the $750 it had
                         just set. payment-curve.js applies the same test as the
                         handle moves, off data-curve-committed; a null pool (the
                         course follows the minimums) matches nothing. --}}
                    @php($committedPool = $settings->monthly_pool === null ? null : (float) $settings->monthly_pool)
                    @php($atCommitted = $committedPool !== null && abs($curve['points'][$curve['selected']] - $committedPool) < 0.005)
                    <button type="submit" class="btn btn-primary btn-wrap" data-curve-commit
                            data-curve-committed="{{ $committedPool === null ? '' : \App\Support\Money::plain($committedPool) }}" @disabled($atCommitted)>
                        @if ($atCommitted)
                            <x-money :amount="$committedPool" /> is your monthly amount
                        @else
                            Set <x-money :amount="$curve['points'][$curve['selected']]" /> as my monthly amount
                        @endif
                    </button>
                    <p class="form-text mt-2 mb-0">Saves it as <strong>Monthly amount for debt</strong> in
                        <em>Your current course</em> above, and every figure on this page is re-projected from
                        it. Your debts, plans and budget are not touched.</p>
                </form>
            </div>
        </div>
    @endif

    @includeWhen($choices, 'debts.partials._rollover-choices', ['choices' => $choices])

    {{-- Every plan against the baseline. The comparison is scalar per plan —
         months and dollars — so it is a table rather than the insurance
         planner's chart, which compares a coverage series per plan. --}}
    <div class="card mb-4">
        {{-- The insurance Overview's header-button pattern: the action belongs
             on the card about the thing, and it is named for the tab it opens. --}}
        <div class="card-header d-flex flex-wrap justify-content-between align-items-center gap-2">
            <span>How your plans compare</span>
            <a class="btn btn-sm btn-primary text-nowrap" href="{{ route('debt-plans.index') }}">
                Plans &rarr;
            </a>
        </div>
        <div class="card-body p-0">
            <div class="table-responsive">
                <table class="table table-hover mb-0 table-stack">
                    <thead>
                        <tr>
                            <th>Plan</th>
                            <th class="text-end">{{ $course['leaves_loans'] ? 'Paid down by' : 'Debt-free' }}</th>
                            {{-- The figure the reader actually has to find each
                                 month. Another scalar, so the table stays a
                                 table; without it two plans were ranked on
                                 total cost with nothing saying one of them
                                 costs $200/mo more to follow. --}}
                            <th class="text-end">Monthly</th>
                            <th class="text-end">Interest</th>
                            <th class="text-end">Fees</th>
                            <th class="text-end">Total cost</th>
                            <th class="text-end">vs. current course</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach (array_merge([$comparison['baseline']], $comparison['plans']) as $row)
                            <tr @class(['table-active' => $row['is_baseline']])>
                                <td>
                                    {{ $row['name'] }}
                                    @if ($row['is_baseline'])
                                        <div class="small text-muted">Your debts as they stand, changing nothing</div>
                                    @endif
                                </td>
                                <td class="text-end stack-half" data-label="{{ $course['leaves_loans'] ? 'Paid down by' : 'Debt-free' }}">
                                    @if ($row['never_pays_off'])
                                        <span class="text-danger">Never</span>
                                    @else
                                        {{ $row['debt_free_date'] }}
                                        @if ($row['held_balance'] > 0)
                                            <div class="small text-muted">targets met, <x-money :amount="$row['held_balance']" /> still owed</div>
                                        @endif
                                    @endif
                                </td>
                                <td class="text-end stack-half" data-label="Monthly">
                                    <x-money :amount="$row['monthly_total'] + $row['kept_monthly']" />
                                    {{-- Every plan following the course shows the
                                         same figure as the baseline, which is the
                                         point — the row then isolates what its
                                         actions do. Saying where the figure came
                                         from is what stops that reading as a
                                         coincidence. --}}
                                    @unless ($row['is_baseline'])
                                        <div class="small text-muted">
                                            {{ $row['pool_inherited'] ? 'your current course' : "this plan's own" }}
                                        </div>
                                    @endunless
                                    {{-- Ranking on total cost alone is what this
                                         column was added to stop; a plan the
                                         budget cannot fund is the other half of
                                         the same problem. --}}
                                    @if ($capacity && ! $capacity->blind() && $row['monthly_total'] > $capacity->fundedCeiling() + 0.005)
                                        <div><span class="badge text-bg-warning">Over budget</span></div>
                                    @endif
                                </td>
                                <td class="text-end stack-half" data-label="Interest">
                                    @if ($row['total_interest'] === null)
                                        <span class="text-muted">&mdash;</span>
                                    @else
                                        <x-money :amount="$row['total_interest']" />
                                    @endif
                                </td>
                                <td class="text-end stack-half" data-label="Fees">
                                    @if ($row['fees'] > 0)
                                        <x-money :amount="$row['fees']" />
                                    @else
                                        <span class="text-muted">&mdash;</span>
                                    @endif
                                </td>
                                <td class="text-end stack-half" data-label="Total cost">
                                    @if ($row['total_cost'] === null)
                                        <span class="text-muted">&mdash;</span>
                                    @else
                                        <strong><x-money :amount="$row['total_cost']" /></strong>
                                    @endif
                                </td>
                                <td class="text-end stack-half" data-label="vs. current course">
                                    @if ($row['is_baseline'])
                                        <span class="text-muted">&mdash;</span>
                                    @elseif (($row['saved'] ?? null) === null)
                                        <span class="text-muted">&mdash;</span>
                                    @elseif ($row['saved'] > 0)
                                        <span class="text-success">saves <x-money :amount="$row['saved']" /></span>
                                        @if ($row['months_saved'] > 0)
                                            <div class="small text-success">{{ $row['months_saved'] }}
                                                {{ Str::plural('month', $row['months_saved']) }} sooner</div>
                                        @endif
                                    @elseif ($row['saved'] < 0)
                                        <span class="text-danger">costs <x-money :amount="abs($row['saved'])" /> more</span>
                                    @else
                                        <span class="text-muted">no change</span>
                                    @endif
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        </div>
    </div>
@endif
@endsection

@push('scripts')
@if ($curve ?? null)
    <script type="module" @cspNonce>
        window.initPaymentCurve(@js($curve));
    </script>
@endif
@endpush
