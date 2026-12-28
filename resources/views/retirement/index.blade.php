@extends('layouts.app')

@section('title', 'Finuoso: Retirement Planner')

{{-- Width is a property of the surface: all three retirement tabs agree. --}}
@section('main-class', 'container-fluid container-cards')

@section('content')
@include('retirement.partials._header')

@unless ($plan)
    <div class="alert alert-info">
        Set the age you mean to stop at and how long the money has to last, and this page can start
        projecting.
    </div>

    @include('retirement.partials._situation')
@endunless

@if ($projection && $stage)
    @php($current = $composed['current'] ?? null)
    @php($lastYear = $curve ? $curve['years'][count($curve['years']) - 1] : null)
    @php($funded = $projection['outlook']->funded)
    {{-- 0% grades a plan, and one with nothing saved has not started. The outlook
         keeps its answer: the off-track nudge still says what an empty account
         needs each month. --}}
    @php($score = $funded ? $projection['health_score'] : null)
    @php($runsOut = $current && $funded && $current['depleted_index'] !== null ? $curve['years'][$current['depleted_index']] : null)

    <div class="card mb-4">
        <div class="card-header section-head">
            Outlook
            {{-- One link for the whole card, not one per figure: the modal's own
                 footer reaches the pot and the sustainable spend through the
                 explainer's related() list. See the explain-modal rule. --}}
            <div class="d-flex align-items-center gap-3">
                @if ($score !== null)
                    <x-explain-link key="retirement.health" collapse="sm" />
                @endif
                <span class="badge text-bg-secondary" title="{{ $stage->description() }}">{{ $stage->label() }}</span>
            </div>
        </div>
        <div class="card-body">
            {{-- The stage decides which figure leads, and nothing else about
                 this row: the same four stats in the same card, reordered. What
                 someone still building needs first is whether the pot gets
                 there; what someone already drawing on it needs first is how
                 long it lasts. See App\Enums\LifeStage. --}}
            <div class="row text-center g-3">
                @if ($stage->leadsWithDrawdown())
                    <div class="col-md-3">
                        <div class="fs-2 fw-bold {{ ! $funded ? 'text-body-secondary' : ($runsOut ? 'text-danger' : 'text-success') }}">
                            {{ $funded ? ($runsOut ?? 'Lasts') : '—' }}
                        </div>
                        <div class="text-body-secondary">
                            {{ ! $funded ? 'Nothing saved yet' : ($runsOut ? 'The money runs out' : 'Still has money past '.$lastYear) }}
                        </div>
                    </div>
                @endif

                <div class="col-md-3">
                    <div class="fs-2 fw-bold
                        {{ $score === null ? 'text-body-secondary' : ($projection['status'] === 'on_track' ? 'text-success' : ($projection['status'] === 'at_risk' ? 'text-warning-emphasis' : 'text-danger')) }}">
                        {{ $score !== null ? $score.'%' : '—' }}
                    </div>
                    <div class="text-body-secondary">Retirement health
                        ({{ ! $funded ? 'not scored yet' : ['on_track' => 'on track', 'at_risk' => 'at risk', 'off_track' => 'off track', 'unknown' => 'unknown'][$projection['status']] }})</div>
                </div>

                <div class="col-md-3">
                    <div class="fs-4"><x-money :amount="$projection['projected_total']" :precision="0" /></div>
                    {{-- Said wherever the pot is quoted against the need: it is
                         what the accounts are worth once spent, so a pre-tax
                         401(k) counts net of the retirement tax rate. --}}
                    @if ((float) $plan->retirement_tax_rate_pct > 0 && $accounts->contains(fn ($a) => $a->tax_treatment->taxedOnWithdrawal()))
                        <div class="small text-body-secondary" data-retirement-tax>After {{ rtrim(rtrim(number_format((float) $plan->retirement_tax_rate_pct, 2), '0'), '.') }}% tax on pre-tax accounts</div>
                    @endif
                    {{-- What the pot has to clear, not what someone typed. The
                         required figure is printed whether or not the reader
                         set a target of their own, so the honest number is
                         never the one that got overridden off the screen. --}}
                    <div class="text-body-secondary">Projected at {{ $plan->target_retirement_age }}
                        @if ($projection['required_pot'] === null)
                            &mdash;
                        @elseif ($projection['has_own_target'])
                            (your target <x-money :amount="$projection['target_amount']" :precision="0" />,
                            needs <x-money :amount="$projection['required_pot']" :precision="0" />)
                        @else
                            (needs <x-money :amount="$projection['required_pot']" :precision="0" />)
                        @endif
                    </div>
                </div>

                @unless ($stage->leadsWithDrawdown())
                    <div class="col-md-3">
                        <div class="fs-4">{{ intdiv($projection['months_to_retirement'], 12) }}y {{ $projection['months_to_retirement'] % 12 }}m</div>
                        <div class="text-body-secondary">Until retirement ({{ $projection['retirement_year'] }})</div>
                    </div>
                @endunless

                <div class="col-md-3">
                    <div class="fs-4">
                        @if ($projection['required_monthly_contribution'] !== null)
                            <x-money :amount="$projection['required_monthly_contribution']" />
                        @else
                            &mdash;
                        @endif
                    </div>
                    <div class="text-body-secondary">Monthly contribution needed to make it last</div>
                </div>
            </div>

            {{-- The deficit, said in the two forms anyone can act on. Both fall
                 out of the same affine identity the sliders rest on, so they
                 are the *same* statement pulled through two levers and can
                 never disagree; a lever that has run out (no contributing
                 months left, nothing ever withdrawn) is simply omitted. It
                 describes the course as *stored*, not wherever the sliders
                 happen to be sitting, which is why it is server-rendered and
                 retirement-chart.js never touches it. --}}
            @php($outlook = $projection['outlook'])
            @if (! $funded)
                {{-- Before the shortfall: "spend $3,000 a month less" is true of
                     an empty plan and no use to anyone. --}}
                <div class="alert alert-info mb-0 mt-3">
                    <strong>Nothing saved yet.</strong>
                    @if ($accounts->isEmpty())
                        Add what you have saved for retirement, or what you mean to put in each month, and
                        this page can say how long it lasts.
                        @if ($investmentLedgers > 0)
                            You already track {{ $investmentLedgers }} investment
                            {{ Str::plural('account', $investmentLedgers) }} in Finuoso, and can add
                            {{ $investmentLedgers === 1 ? 'it' : 'any of them' }} from there without retyping the balance.
                        @endif
                    @else
                        Give your accounts a balance or a monthly contribution, and this page can say how
                        long it lasts.
                    @endif
                    <a href="{{ route('retirement.accounts') }}" class="alert-link text-nowrap">Go to Accounts</a>
                </div>
            @elseif ($projection['status'] === 'unknown')
                <div class="alert alert-info mb-0 mt-3">
                    Retirement health waits on one figure: what your retirement will cost.
                    <button type="button" class="btn btn-link p-0 align-baseline"
                            data-bs-toggle="modal" data-bs-target="#spendModal">Work it out from your spending</button>
                    and this becomes a real answer.
                </div>
            @elseif ($outlook->isShort() && ($outlook->contributionGap() > 0 || $outlook->spendGap() > 0))
                <div class="alert {{ $projection['status'] === 'off_track' ? 'alert-danger' : 'alert-warning' }} mb-0 mt-3">
                    @if ($outlook->depletedIndex !== null)
                        <strong>This runs out before your plan until age.</strong>
                    @else
                        <strong>This falls short of what the drawdown needs.</strong>
                    @endif
                    To make it last:
                    @php($contributeMore = $outlook->contributionGap() > 0)
                    @php($spendLess = $outlook->spendGap() > 0)
                    @if ($contributeMore)
                        contribute <x-money :amount="$outlook->contributionGap()" /> a month more
                        {{-- The separator is an *echo*, not a directive, so it
                             can sit hard against the bracket before it. A
                             directive cannot: Blade needs a non-word character
                             in front of its @, and "or" followed immediately by
                             endif compiles to literal text, leaving the if
                             unclosed and 500ing the page. --}}
                        (<x-money :amount="$outlook->requiredContribution" /> in total){{ $spendLess ? ', or' : '.' }}
                    @endif
                    @if ($spendLess)
                        plan to spend <x-money :amount="$outlook->spendGap()" /> a month less
                        (<x-money :amount="$outlook->sustainableSpendMonthly" /> a month).
                    @endif
                    {{-- Both of those are today's money, and both describe the
                         course as *saved*. The sliders' own "Makes the money
                         last" ticks track whatever is being tried out, so the
                         two can name different figures mid-drag; saying which
                         is which is cheaper than either syncing this card to
                         the handles or letting the reader find the clash. --}}
                    <div class="small text-body-secondary mt-1">
                        In today's money, for your saved settings — the ticks on the sliders below
                        follow whatever you are trying out.
                    </div>
                </div>
            @endif

            {{-- A separate finding from the alert above: not that the plan
                 falls short of its own target, but that the target itself is
                 set below what the drawdown needs — the case that lets the
                 score read as reassuring while measuring against the wrong
                 bar. See "an override that undercuts the required pot" in
                 the derived-target rule, docs/retirement-rules.md. --}}
            @if ($funded && $projection['has_own_target'] && $projection['target_amount'] < $projection['required_pot'])
                <div class="alert alert-warning mb-0 mt-3">
                    <strong>Your target is below what the drawdown actually needs.</strong>
                    The score above is measured against your own figure —
                    <x-money :amount="$projection['target_amount']" :precision="0" /> — not the
                    <x-money :amount="$projection['required_pot']" :precision="0" /> the plan needs to last.
                </div>
            @endif
        </div>
    </div>
@endif

@if ($curve)
    <div class="card mb-4">
        <div class="card-header d-flex flex-wrap justify-content-between align-items-center gap-2">
            <span>
                @if ($stage?->leadsWithDrawdown())
                    How long does this last?
                @else
                    What would saving more, or spending less, buy?
                @endif
            </span>

            {{-- Neither a view preference nor a toggle, and the difference is
                 the point: a percentile fan is not affine in either slider, so
                 it cannot ship with the series and be revealed by CSS the way
                 the old best/worst-case band was. It has to be computed for the
                 exact figures the handles are on, which makes it a button whose
                 answer clears the moment one moves. See the Monte Carlo rule. --}}
            <div class="d-flex flex-wrap align-items-center gap-2">
                {{-- data-explain-live: this one describes a *course* rather than
                     the stored situation, so explain.js reads the two handles
                     off the page at the moment the dialog opens rather than
                     freezing the positions the page loaded with. --}}
                <x-explain-link key="retirement.simulation" data-explain-live="retirement"
                                label="What is this?" collapse="sm" class="me-1" />
                <label class="visually-hidden" for="simulationCourse">Course to simulate</label>
                <select class="form-select form-select-sm w-auto" id="simulationCourse">
                    @foreach ($curve['series'] as $series)
                        <option value="{{ $series['key'] }}">{{ $series['label'] }}</option>
                    @endforeach
                </select>
                <button type="button" class="btn btn-sm btn-outline-primary text-nowrap" id="runSimulation"
                        data-label-idle="Run simulation" data-label-stale="Run again">
                    Run simulation
                </button>
            </div>
        </div>
        <div class="card-body">
            @include('retirement.partials._retirement-axis', ['curve' => $curve])

            {{-- Committing the sliders is what turns a what-if into the course,
                 and it is **one** commit because they draw one curve. Two forms
                 stood here for a while and each wrote half the picture: saving
                 the contribution reloaded the page, which reset the spend handle
                 and threw away the other half of what had just been decided.
                 The browser keeps both hidden fields in step as the handles
                 move; the confirm modal fetches what the pair would do. --}}
            {{-- The two committed figures, so the browser can tell whether
                 anything is actually pending. They are the *stored* values, not
                 the handles' opening positions: those agree except when nothing
                 has ever been saved for the spend, and that case must read as
                 pending, because saving would write something. Empty means
                 null, which is not zero. retirement-model.js applies the same
                 test RetirementController::modelChanges() does. --}}
            <form method="post" action="{{ route('retirement.model.update') }}" id="modelForm"
                  data-model-committed-contribution="{{ \App\Support\Money::plain($curve['contribution']['current']) }}"
                  data-model-committed-spend="{{ $curve['spend']['chosen'] === null ? '' : \App\Support\Money::plain($curve['spend']['chosen']) }}">
                @csrf
                @method('PUT')
                @if ($accounts->isNotEmpty())
                    <input type="hidden" name="monthly_contribution"
                           value="{{ $curve['contribution']['current'] }}" data-curve-contribution>
                @endif
                <input type="hidden" name="retirement_spend_monthly"
                       value="{{ $curve['spend']['current'] }}" data-curve-spend>

                {{-- Where the guided worksheet parks its rows until this form
                     is saved. Empty on every ordinary visit; the endpoint
                     treats the whole block as optional. --}}
                <div data-model-estimate hidden></div>

                {{-- Both open disabled and are enabled from the browser, which
                     is the honest default: with JavaScript dead the sliders do
                     not move either, so there is nothing to save and nothing to
                     reset. --}}
                <div class="d-flex flex-wrap align-items-center gap-2 mt-3">
                    <button type="button" class="btn btn-sm btn-primary" data-model-save disabled
                            data-bs-toggle="modal" data-bs-target="#modelConfirmModal">Save these settings</button>
                    <button type="button" class="btn btn-sm btn-outline-secondary" data-model-reset disabled>
                        Reset
                    </button>
                </div>

                {{-- The assignment stands on its own line rather than butted
                     against the word before it: Blade's directive pattern needs
                     a non-word character in front of the @, so "a month@php(...)"
                     compiles to literal text and the variable is never set. --}}
                @php($derivation = $plan->spendDerivation())
                <p class="form-text mt-2 mb-0">
                    @if ($accounts->isNotEmpty())
                        Your contribution is split across your accounts as they are weighted now.
                    @endif
                    @if ($plan->retirement_spend_monthly === null)
                        Nothing is saved yet for what retirement costs, so that handle opens on
                        today's budget carried forward.
                    @elseif ($derivation->isDerived())
                        You currently plan to spend <x-money :amount="$plan->retirement_spend_monthly" />
                        a month, worked out from {{ $derivation->sourceYear }}.
                    @else
                        You currently plan to spend <x-money :amount="$plan->retirement_spend_monthly" />
                        a month.
                    @endif
                </p>
            </form>
        </div>
    </div>

    {{-- One row per course, live under both sliders. The server renders each
         figure at the handles' opening positions so the table is right before
         any script runs; retirement-chart.js patches the two columns that move
         rather than repainting the card. --}}
    <div class="card mb-4">
        <div class="card-header">How each course compares</div>
        <div class="table-responsive">
            <table class="table table-sm mb-0 align-middle table-stack">
                <thead>
                    <tr>
                        <th>Course</th>
                        <th>Retires</th>
                        <th class="text-end">Return</th>
                        <th class="text-end">Pot at retirement</th>
                        <th class="text-center d-none d-md-table-cell" aria-hidden="true"></th>
                        <th>Money lasts until</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach ($curve['series'] as $series)
                        @php($result = $composed[$series['key']] ?? null)
                        @php($depleted = $result ? $result['depleted_index'] : null)
                        <tr>
                            <td>
                                <span class="viz-legend-key d-inline-block me-1"
                                      style="background: var(--viz-s{{ $series['slot'] }})"></span>
                                {{ $series['label'] }}
                            </td>
                            <td class="stack-half" data-label="Retires">{{ $series['retirement_year'] }}</td>
                            {{-- The return alone. A "±3" used to sit beside it,
                                 naming the band this table stood under; with
                                 the band replaced by a fan the reader runs on
                                 demand, that figure had nothing on screen left
                                 to refer to. The strategy cards still print it,
                                 where it describes the mix rather than an
                                 outcome. --}}
                            <td class="text-end stack-half" data-label="Return">
                                {{ rtrim(rtrim(number_format($series['return_pct'], 2), '0'), '.') }}%
                            </td>
                            <td class="text-end stack-half" data-label="Pot at retirement" data-course-pot="{{ $series['key'] }}">
                                <x-money :amount="$result['at_retirement'] ?? 0" />
                            </td>
                            <td class="text-center text-body-secondary d-none d-md-table-cell" aria-hidden="true">&rarr;</td>
                            @php($lastsYear = $depleted === null ? $curve['years'][count($curve['years']) - 1] : $curve['years'][$depleted])
                            @php($holds = $result['funded'] ?? false)
                            <td data-course-depleted="{{ $series['key'] }}" data-label="Money lasts until"
                                class="stack-half {{ ! $holds ? 'text-body-secondary' : ($depleted === null ? 'text-success' : 'text-danger') }}">
                                @if ($holds)
                                    {{ $depleted === null ? 'Not before '.$lastsYear : $lastsYear }}
                                    <span class="text-body-secondary">(Age: {{ $lastsYear - $plan->birth_date->year }})</span>
                                @else
                                    Nothing saved yet
                                @endif
                            </td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>

        @if ($strategies->isEmpty())
            <div class="card-footer text-body-secondary small">
                Only your current course so far.
                <a href="{{ route('retirement.strategies.index') }}">Save a strategy</a> to compare a
                different risk level or retirement age against it.
            </div>
        @endif
    </div>

    {{-- Facts about the person, so they sit with the situation rather than with
         the strategies: a pension you will draw is true whichever way you
         invest, which is why every course above already includes these. The
         same placement argument the one retirement-spend figure makes. --}}
    <div class="card mb-4">
        <div class="card-header section-head">
            <span>What else happens along the way</span>
            <button type="button" class="btn btn-sm btn-outline-primary"
                    data-bs-toggle="modal" data-bs-target="#milestoneModal" data-mode="new">Add milestone</button>
        </div>
        <div class="card-body">
            @include('retirement.partials._milestone-list', [
                'milestones' => $milestones->whereNull('strategy_id'),
                'blurb' => 'Nothing yet. Social Security or a pension starting at 67, an inheritance,
                            selling a house, spending less once you slow down — anything dated that
                            changes the picture. These count on every course above.',
            ])
        </div>
    </div>
@endif

@if ($plan)
    @include('retirement.partials._situation')
    @include('retirement.partials._spend-modal')
    @include('retirement.partials._milestone-modal')
    {{-- No longer gated on having accounts: the spend half of the commit is
         about the situation, and a user with no accounts still saves it here. --}}
    @include('retirement.partials._model-confirm-modal')
@endif
@endsection

@push('scripts')
    @if ($curve)
        <script type="module" @cspNonce>
            window.initRetirementChart(@js($curve));
        </script>
    @endif
@endpush
