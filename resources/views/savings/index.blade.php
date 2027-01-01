@extends('layouts.app')

@section('title', 'Finuoso: Savings Goals')

@section('content')
<x-page-header
    title="Savings Goals"
    lead="Set a target — with a date, or without one — and see what you've saved against where you should be by now." />

<x-flash-errors />

{{-- Two nudges carried on the page they are about, each only while its rule is
     Showing — see GuidanceEvaluator::carried(). high-apr-vs-savings because this
     is where the money it talks about is being set aside; goal-balance-stale
     because a dated goal's saved-so-far is a figure nobody else watches. --}}
<x-guidance-nudge :nudge="$debtNudge" />
<x-guidance-nudge :nudge="$staleNudge" />
<x-guidance-arrival :arrival="$arrival" />

@if ($goals->contains(fn ($goal) => $goal->target_source === \App\Enums\GoalTargetSource::MonthsOfExpenses))
    <x-situation-ask id="askIncomePattern" title="Your income"
        :facts="[\App\Situation\SituationFact::IncomePattern]">
        Is your pay about the same every month? The answer says how many months your emergency fund should cover.
    </x-situation-ask>
@endif

<div class="section-head mb-3">
    <span class="text-muted">
        @if ($goals->isNotEmpty())
            <x-goal-status-summary :goals="$goals" />
        @endif
    </span>
    <span class="d-flex gap-2">
        {{-- Manual goals only — a linked goal's figure is a live sum and was
             never stale. The page it reaches covers debts too; see
             App\Services\StaleFigureReview. --}}
        <a class="btn btn-outline-secondary" href="{{ route('balances.index') }}">Update balances</a>
        <button type="button" class="btn btn-primary" data-bs-toggle="modal" data-bs-target="#goalModal"
                @if ($saveFor)
                    data-guidance-arrival="saving"
                    data-seed-name="Pay off {{ $saveFor->name }}"
                    data-seed-date="{{ $saveFor->promo_ends_on->toDateString() }}"
                    data-seed-debt="{{ $saveFor->id }}"
                @endif
                data-mode="new">New Goal</button>
    </span>
</div>

@if ($goals->isEmpty())
    <div class="alert alert-info text-center">No savings goals yet — create your first one.</div>
@else
    <div class="row row-cols-1 row-cols-md-2 g-3">
        @foreach ($goals as $goal)
            @php($status = $goal->status())
            <div class="col">
                <div @class(['card', 'h-100', 'border-warning border-2' => $arrival?->highlights($goal->id, 'goal_ids')])>
                    <div class="card-body">
                        <div class="d-flex justify-content-between align-items-start">
                            <h5 class="card-title">{{ $goal->name }}</h5>
                            <span class="badge {{ $status->badgeClass() }}">{{ $status->label() }}</span>
                        </div>
                        <p class="card-text mb-2">
                            <x-money :amount="$goal->currentAmount()" /> of <x-money :amount="$goal->target_amount" />
                            @unless ($goal->isOngoing()) by {{ $goal->target_date->format('M j, Y') }} @endunless
                            @if ($goal->accounts->isNotEmpty())
                                <br><small class="text-muted">Linked to {{ $goal->accounts->pluck('name')->join(', ') }}</small>
                            @endif
                        </p>
                        <x-goal-progress :goal="$goal" class="mb-1" />
                        @if ($goal->isOngoing())
                            @if ($goal->remainingAmount() > 0)
                                <div class="small"><strong><x-money :amount="$goal->remainingAmount()" /></strong> still needed</div>
                            @endif
                            <small class="text-muted">Ongoing — no target date</small>
                        @else
                            {{-- expectedProgress() is null for an ongoing goal, and
                                 round(null * 100) prints a confident 0%. --}}
                            <small class="text-muted">Expected by now: {{ round($goal->expectedProgress() * 100) }}%</small>
                            {{-- What the target costs from here. Absent once the
                                 goal is funded or its date has passed; see GoalPace. --}}
                            @php($pace = \App\Support\GoalPace::for($goal))
                            @if ($pace)
                                <div class="small mt-1">
                                    Save <strong><x-money :amount="$pace->monthly" /></strong> a month for the
                                    next {{ $pace->monthsLeft }} {{ Str::plural('month', $pace->monthsLeft) }} to get there on time
                                </div>
                            @endif
                        @endif
                        {{-- The budget line that pays in, against what the goals on it
                             need: a warning when it falls short, a quiet line when
                             it covers them. Copy from GoalFunding, which the
                             dashboard spotlight shares. --}}
                        @php($funded = $funding->get($goal->id))
                        @if ($funded)
                            <div @class(['small mt-1', 'text-warning-emphasis' => $funded->isShort(), 'text-muted' => ! $funded->isShort()])
                                 data-goal-funding>{{ $funded->sentence() }}</div>
                        @endif
                        @if ($goal->isDerived())
                            @php($recipe = $goal->targetDerivation())
                            <div class="small text-muted mt-2">
                                <span class="badge text-bg-light">{{ $goal->target_source->label() }}</span>
                                @if ($recipe->isDerived() && $recipe->basis > 0)
                                    @if ($goal->target_source->multiplied())
                                        {{ $recipe->months() }} months at
                                        <x-money :amount="$recipe->basis" /> a month
                                        @if ($recipe->groups())
                                            across {{ implode(', ', $recipe->groups()) }}
                                        @endif
                                        @if ($recipe->skipsIncomeTax())
                                            without income tax
                                        @endif
                                    @else
                                        {{-- The words come from the source, never a
                                             literal: "a year" is the sinking fund's
                                             phrase and reads as nonsense against a
                                             card balance. See basisSuffix(). --}}
                                        <x-money :amount="$recipe->basis" /> {{ $goal->target_source->basisSuffix() }}
                                    @endif
                                    when you set it
                                @endif
                            </div>
                            {{-- Already filtered to the drifts worth acting on,
                                 by the same test GoalTargetDriftedRule applies. --}}
                            @php($moved = $drift->get($goal->id))
                            @if ($moved)
                                <div class="alert {{ $moved['delta'] > 0 ? 'alert-warning' : 'alert-success' }} small mt-2 mb-0 d-flex justify-content-between align-items-center gap-2">
                                    {{-- Nothing may follow a money component immediately: the
                                         component file ends in a newline, so a period written
                                         after one renders as " ." with a gap. The sentence is
                                         shaped to end in words instead. --}}
                                    <span>
                                        @if (($moved['due'] ?? null) !== null)
                                            Next due {{ $moved['due']->format('M j, Y') }}.
                                        @endif
                                        That recipe now works out to <x-money :amount="$moved['now']" />
                                        @if (abs($moved['delta']) >= 0.01)
                                            — <x-money :amount="abs($moved['delta'])" />
                                            {{ $moved['delta'] > 0 ? 'more' : 'less' }} than when you set it.
                                        @else
                                            as before.
                                        @endif
                                    </span>
                                    <form method="post" action="{{ route('savings-goals.retarget', $goal) }}">
                                        @csrf @method('PUT')
                                        <button type="submit" class="btn btn-sm btn-outline-secondary text-nowrap">Update</button>
                                    </form>
                                </div>
                            @endif
                            {{-- The debt source's verdict, drawn a year later as
                                 well as at creation: a goal saving beside an
                                 expensive balance is one the app should still be
                                 clear about, not one it warned about once. Only
                                 the debt source ever supplies this, and only when
                                 it has something to say. --}}
                            @php($caution = $cautions->get($goal->id))
                            @if ($caution)
                                <div class="alert {{ $caution->verdict->alertClass() }} small mt-2 mb-0">
                                    {{ $caution->text }}
                                </div>
                            @endif
                        @endif
                    </div>
                    <div class="card-footer d-flex justify-content-end gap-2">
                        {{-- Finish comes first because it is the affirmative
                             ending and Delete is the destructive one; a reader
                             done with a goal should meet "finished" before
                             "deleted". It carries the goal's own figures so the
                             modal opens populated, but every number the confirm
                             quotes comes back from the preview endpoint — see
                             the close-out rule. --}}
                        <button type="button" class="btn btn-sm btn-outline-success"
                                data-bs-toggle="modal" data-bs-target="#goalFinishModal"
                                data-goal-id="{{ $goal->id }}"
                                data-goal-name="{{ $goal->name }}"
                                data-goal-saved="{{ \App\Support\Money::plain($goal->currentAmount()) }}"
                                @if ($arrival?->opens($goal->id, 'finish'))
                                    data-guidance-arrival="finish"
                                @endif
                                data-goal-linked="{{ $goal->accounts->isNotEmpty() ? '1' : '' }}">Finish</button>
                        <button type="button" class="btn btn-sm btn-outline-primary"
                                data-bs-toggle="modal" data-bs-target="#goalModal"
                                data-mode="edit"
                                data-id="{{ $goal->id }}"
                                data-name="{{ $goal->name }}"
                                data-target="{{ $goal->target_amount }}"
                                data-date="{{ $goal->target_date?->toDateString() }}"
                                {{-- Rendered even for an ongoing goal: that is the
                                     preserved anchor, and populating the hidden field
                                     with it is what makes un-ticking Ongoing restore
                                     the real start date rather than a blank. --}}
                                data-start="{{ $goal->started_on->toDateString() }}"
                                data-ongoing="{{ $goal->isOngoing() ? '1' : '' }}"
                                data-accounts="{{ $goal->accounts->pluck('id')->join(',') }}"
                                data-funding="{{ $goal->category_id }}"
                                data-current="{{ $goal->current_amount }}"
                                @if ($goal->isDerived())
                                    @php($recipe = $goal->targetDerivation())
                                    data-source="{{ $goal->target_source->value }}"
                                    data-months="{{ $recipe->months() }}"
                                    data-groups="{{ implode('|', $recipe->groups()) }}"
                                    data-category="{{ $recipe->params['category_id'] ?? '' }}"
                                    data-group-name="{{ $recipe->params['group_name'] ?? '' }}"
                                    data-bill="{{ $recipe->params['bill_id'] ?? '' }}"
                                    data-debts="{{ implode(',', $recipe->params['debt_ids'] ?? []) }}"
                                    data-scenario="{{ $recipe->params['scenario_id'] ?? '' }}"
                                    data-cushion="{{ $recipe->cushion() === null ? '' : \App\Support\Money::plain($recipe->cushion()) }}"
                                    data-hold-month="{{ $recipe->holdsMonth() ? '1' : '' }}"
                                    data-skip-tax="{{ $recipe->skipsIncomeTax() ? '1' : '' }}"
                                @endif
                                @if ($arrival?->opens($goal->id, 'cushion'))
                                    data-guidance-arrival="cushion"
                                @elseif ($arrival?->opens($goal->id, 'months'))
                                    data-guidance-arrival="months"
                                @endif
                                >Edit</button>
                        <form method="post" action="{{ route('savings-goals.destroy', $goal) }}"
                              data-confirm="Delete this goal?">
                            @csrf @method('DELETE')
                            <button type="submit" class="btn btn-sm btn-outline-danger">Delete</button>
                        </form>
                    </div>
                </div>
            </div>
        @endforeach
    </div>
@endif

@if ($finished->isNotEmpty())
    {{-- Finished goals: out of every live figure, still on the page.

         Collapsed, and the `collapsed` class ships with aria-expanded="false" —
         the follow-ups done-list carries the same warning, because the two are
         what CSS reads to pick between the when-collapsed and when-expanded
         labels, and a mismatch inverts the button's text on first paint. --}}
    <div class="mt-5">
        <button class="btn btn-sm btn-outline-secondary collapse-toggle collapsed" type="button"
                data-bs-toggle="collapse" data-bs-target="#finishedGoals"
                aria-expanded="false" aria-controls="finishedGoals">
            <span class="when-collapsed">Show finished ({{ $finished->count() }})</span>
            <span class="when-expanded">Hide finished</span>
        </button>

        <div class="collapse mt-3" id="finishedGoals">
            <ul class="list-group">
                @foreach ($finished as $goal)
                    <li class="list-group-item d-flex justify-content-between align-items-center flex-wrap gap-2">
                        <span>
                            <strong>{{ $goal->name }}</strong>
                            <span class="text-body-secondary small">
                                &mdash; finished {{ App\Support\UserClock::local($goal->closed_at)->format('M j, Y') }}
                                {{-- Only said where there was one. A goal closed
                                     with nothing spent is a goal the reader simply
                                     stopped keeping, and inventing "$0.00 spent"
                                     for it would read as a failure rather than a
                                     decision. --}}
                                @if ((float) $goal->closed_spent > 0)
                                    {{-- Folded into one php directive so no
                                         directive ends up glued to a word. Blade's
                                         directive pattern will not match one whose
                                         preceding character is a word character, so
                                         "spent" followed immediately by an if is
                                         left as literal text and its endif then
                                         compiles alone — a 500 whose message points
                                         nowhere near the line. --}}
                                    @php($spentOn = $goal->closed_note ? ' spent on '.$goal->closed_note : ' spent')
                                    &middot; <x-money :amount="$goal->closed_spent" />{{ $spentOn }}
                                @endif
                                @if ($goal->closedLeftover() > 0)
                                    &middot; <x-money :amount="$goal->closedLeftover()" /> left over
                                @endif
                            </span>
                        </span>
                        <span class="d-flex gap-2">
                            <form method="post" action="{{ route('savings-goals.reopen', $goal) }}">
                                @csrf @method('DELETE')
                                <button type="submit" class="btn btn-sm btn-outline-secondary">Reopen</button>
                            </form>
                            {{-- Still deletable: closing is "this is finished",
                                 deleting is "I do not want the record", and a
                                 reader doing the second should not have to undo
                                 the first on the way. --}}
                            <form method="post" action="{{ route('savings-goals.destroy', $goal) }}"
                                  data-confirm="Delete this goal? Its record goes with it.">
                                @csrf @method('DELETE')
                                <button type="submit" class="btn btn-sm btn-outline-danger">Delete</button>
                            </form>
                        </span>
                    </li>
                @endforeach
            </ul>
        </div>
    </div>
@endif

@include('savings.partials._finish-modal')

{{-- Create/edit modal --}}
<div class="modal fade" id="goalModal" tabindex="-1" aria-hidden="true" data-bs-backdrop="static">
    <div class="modal-dialog modal-dialog-centered">
        <form class="modal-content" method="post" data-modal-form id="goalForm" action="{{ route('savings-goals.store') }}">
            @csrf
            <input type="hidden" name="_method" id="goalMethod" value="POST">
            <div class="modal-header">
                <h5 class="modal-title" id="goalModalTitle">New Goal</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body">
                <div class="mb-3">
                    <label class="form-label fw-bold" for="goalName">Name</label>
                    <input type="text" class="form-control" id="goalName" name="name" maxlength="60" required>
                </div>
                <div class="mb-3">
                    <label class="form-label fw-bold" for="goalTarget">Target amount</label>
                    <div class="input-group">
                        <span class="input-group-text">$</span>
                        <input type="text" inputmode="decimal" class="form-control money-input" id="goalTarget" name="target_amount" required>
                    </div>
                </div>
                {{-- The recipe recommends; the field above is still what gets
                     stored, and the user may round it or type over it. See the
                     derived-target rule in docs/savings-goal-rules.md. --}}
                <div class="mb-3">
                    <label class="form-label fw-bold" for="goalSource">Work this out for me</label>
                    <select class="form-select" id="goalSource" name="target_source">
                        <option value="">No — I'll set the amount myself</option>
                        @foreach ($targetSources as $source)
                            <option value="{{ $source->value }}"
                                    data-description="{{ $source->description() }}">{{ $source->label() }}</option>
                        @endforeach
                    </select>
                    <div class="form-text" id="goalSourceHelp"></div>
                </div>
                {{-- One block per source, all but the chosen one hidden *and
                     disabled*: a disabled control is omitted from FormData
                     natively, and a required one that is merely hidden makes the
                     whole form un-submittable. The ongoing-date rule, applied
                     again. --}}
                <div class="mb-3 d-none" data-goal-params="months_of_expenses">
                    <label class="form-label fw-bold" for="goalMonths">Months of cover</label>
                    <input type="number" class="form-control" id="goalMonths"
                           name="target_params[months]" min="1" max="36" value="6" disabled>
                    @if ($expenseGroups->isNotEmpty())
                        <label class="form-label fw-bold mt-3" for="goalGroups">Count only these groups
                            <span class="fw-normal text-muted">(optional)</span></label>
                        <select class="form-select" id="goalGroups" name="target_params[groups][]"
                                multiple size="4" disabled>
                            @foreach ($expenseGroups as $group)
                                <option value="{{ $group }}">{{ $group }}</option>
                            @endforeach
                        </select>
                        <div class="form-text">Select nothing to count every expense group — the usual answer.
                            Pick a few to size the fund on essentials alone.</div>
                    @endif
                    {{-- Shown once the estimate says there is income tax in the
                         figure. Ticked for a new goal only for someone who is
                         self-employed or has marked their paycheck tax, and
                         never on a goal already saved. --}}
                    <div class="form-check mt-3 d-none" id="goalSkipTaxRow" data-default="{{ $skipTaxByDefault ? '1' : '' }}">
                        <input class="form-check-input" type="checkbox" id="goalSkipTax"
                               name="target_params[skip_income_tax]" value="1" disabled>
                        <label class="form-check-label" for="goalSkipTax">
                            Leave out income tax<span id="goalTaxFigure"></span>
                        </label>
                        <div class="form-text">You owe less of it when your pay stops. Untick this if the
                            amount includes property tax.</div>
                    </div>
                    {{-- The emergency-fund ladder (docs/savings-goal-rules.md): what
                         to keep back while a high-interest debt is paid down. Blank
                         is "not decided", never zero, and the app offers no figure
                         of its own. The factors list is filled from the estimate
                         response and only ever states facts beside the checkbox. --}}
                    <div class="border rounded p-2 mt-3" id="goalCushionSection">
                        <div class="fw-bold mb-1">While paying off expensive debt</div>
                        <label class="form-label mb-1" for="goalCushion">Starter cushion to keep</label>
                        <div class="input-group">
                            <span class="input-group-text">$</span>
                            <input type="text" inputmode="decimal" class="form-control money-input" id="goalCushion"
                                   name="target_params[cushion]" placeholder="Your choice" disabled>
                        </div>
                        <div class="form-text">Enough for a surprise bill: a repair, or an insurance deductible.
                            Money above it is suggested for any debt at {{ App\Support\Rate::plain(App\Support\EmergencyLadder::highRate()) }} APR or more, and the fund is
                            built back to its full target once that debt is gone.</div>
                        <div class="form-check mt-2">
                            <input class="form-check-input" type="checkbox" id="goalHoldMonth"
                                   name="target_params[hold_month]" value="1" disabled>
                            <label class="form-check-label" for="goalHoldMonth">
                                Hold a month of these expenses instead<span id="goalMonthFigure"></span>
                            </label>
                        </div>
                        <div class="small text-body-secondary mt-1 d-none" id="goalHoldFactors"></div>
                    </div>
                </div>
                <div class="mb-3 d-none" data-goal-params="annual_budget">
                    <label class="form-label fw-bold" for="goalBudgetLine">Which budget line?</label>
                    <select class="form-select" id="goalBudgetLine" disabled>
                        <option value="">Choose a budget line…</option>
                        @if ($budgetGroups->isNotEmpty())
                            <optgroup label="Whole groups">
                                @foreach ($budgetGroups as $group)
                                    <option value="grp:{{ $group }}">{{ $group }} — everything under it</option>
                                @endforeach
                            </optgroup>
                        @endif
                        @if ($budgetLines->isNotEmpty())
                            <optgroup label="Single lines">
                                @foreach ($budgetLines as $line)
                                    <option value="cat:{{ $line->id }}">{{ $line->group_name }} / {{ $line->name }}</option>
                                @endforeach
                            </optgroup>
                        @endif
                    </select>
                    {{-- Two fields rather than one encoded value, because that is
                         what the server validates: exactly one of the pair, with
                         the unused one disabled so an empty string cannot satisfy
                         the other's required_without. --}}
                    <input type="hidden" name="target_params[category_id]" id="goalBudgetCategory" disabled>
                    <input type="hidden" name="target_params[group_name]" id="goalBudgetGroup" disabled>
                </div>
                <div class="mb-3 d-none" data-goal-params="next_bill">
                    <label class="form-label fw-bold" for="goalBill">Which bill?</label>
                    <select class="form-select" id="goalBill" name="target_params[bill_id]" disabled>
                        <option value="">Choose a bill…</option>
                        @foreach ($bills as $bill)
                            <option value="{{ $bill->id }}">{{ $bill->name }}</option>
                        @endforeach
                    </select>
                    @if ($bills->isEmpty())
                        <div class="form-text">Add a bill that comes less often than monthly on the
                            <a href="{{ route('bills.index') }}">Bills page</a> first.</div>
                    @endif
                </div>
                <div class="mb-3 d-none" data-goal-params="debt_balances">
                    <label class="form-label fw-bold" for="goalDebts">Which debts?
                        <span class="fw-normal text-muted">(optional)</span></label>
                    <select class="form-select" id="goalDebts" name="target_params[debt_ids][]"
                            multiple size="4" disabled>
                        @foreach ($debts as $debt)
                            <option value="{{ $debt->id }}">{{ $debt->name }}</option>
                        @endforeach
                    </select>
                    <div class="form-text">Select nothing to count every debt.</div>
                </div>
                <div class="mb-3 d-none" data-goal-params="insurance_gap">
                    <label class="form-label fw-bold" for="goalScenario">Which scenario?</label>
                    <select class="form-select" id="goalScenario" name="target_params[scenario_id]" disabled>
                        <option value="">Choose a scenario…</option>
                        @foreach ($insuranceScenarios as $scenario)
                            <option value="{{ $scenario->id }}">{{ $scenario->name }}</option>
                        @endforeach
                    </select>
                </div>
                <div class="alert alert-secondary py-2 px-3 small d-none" id="goalEstimate" aria-live="polite"></div>
                {{-- The debt source's verdict on itself. Its own box rather than
                     more text in the estimate above, because the two say
                     different kinds of thing — one is the figure, this is
                     whether reaching for the figure is the right move — and
                     because this one is the only place in the modal that draws
                     a button. See App\Support\SavingsVersusDebt. --}}
                <div class="alert py-2 px-3 small d-none" id="goalCaution" aria-live="polite">
                    <div id="goalCautionText"></div>
                    <button type="button" class="btn btn-sm btn-outline-secondary mt-2 d-none"
                            id="goalCautionDate"></button>
                </div>
                {{-- No name: the mode *is* the absence of target_date, and a posted
                     flag would be a second representation the two could disagree
                     about. Ticking it disables both date inputs, so the payload says
                     what the column says. --}}
                <div class="mb-3 form-check">
                    <input class="form-check-input" type="checkbox" id="goalOngoing">
                    <label class="form-check-label" for="goalOngoing">Ongoing — no target date</label>
                    <div class="form-text">An ongoing goal is measured against its amount alone: it is
                        fully funded or not fully funded, with no deadline to be ahead of or behind.</div>
                </div>
                <div class="row" id="goalDateFields">
                    <div class="col-sm-6 mb-3">
                        <label class="form-label fw-bold" for="goalStart">Start date</label>
                        <input type="date" class="form-control" id="goalStart" name="started_on">
                        <div class="form-text">Defaults to today.</div>
                    </div>
                    <div class="col-sm-6 mb-3">
                        <label class="form-label fw-bold" for="goalDate">Target date</label>
                        <input type="date" class="form-control" id="goalDate" name="target_date" required>
                    </div>
                </div>
                @if ($accounts->isNotEmpty())
                    <div class="mb-3">
                        <label class="form-label fw-bold" for="goalAccountSelect">Linked accounts</label>
                        <ul class="list-unstyled small mb-2" id="goalAccountList"></ul>
                        <div class="input-group">
                            <select class="form-select" id="goalAccountSelect" aria-label="Account to link">
                                <option value="">Choose an account…</option>
                                @foreach ($accounts as $account)
                                    <option value="{{ $account->id }}"
                                            data-balance="{{ $account->currentBalance() }}">{{ $account->name }}</option>
                                @endforeach
                            </select>
                            <button type="button" class="btn btn-outline-primary" id="goalAccountAdd">Add</button>
                        </div>
                        <div class="form-text">A linked goal uses the accounts' combined balance as its saved amount.</div>
                    </div>
                @endif
                <div class="mb-3">
                    <label class="form-label fw-bold" for="goalCurrent">Saved so far</label>
                    <div class="input-group">
                        <span class="input-group-text">$</span>
                        <input type="text" inputmode="decimal" class="form-control money-input" id="goalCurrent" name="current_amount" value="0" required>
                    </div>
                </div>
                {{-- Only rendered where there is something to pick, as on the
                     retirement account modal. The link is an input to
                     GoalBudgetReconciler, never a figure of its own: the card
                     compares the line's budget with what the goal needs. --}}
                @if ($budgetLines->isNotEmpty())
                    <div class="mb-3">
                        <label class="form-label fw-bold" for="goalFunding">Funded by
                            <span class="text-muted fw-normal">(optional)</span></label>
                        <select data-category-picker class="form-select" id="goalFunding" name="category_id">
                            <x-category-options :categories="$budgetLines" placeholder="— not in my budget —" />
                        </select>
                        <div class="form-text">The budget line you move money into this goal from, such as a
                            <strong>Transfer to Savings</strong> line. The goal then says whether that line
                            covers what it needs each month.</div>
                    </div>
                @endif
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
                <button type="submit" class="btn btn-primary">Save</button>
            </div>
        </form>
    </div>
</div>
@endsection

@push('scripts')
<script type="module" @cspNonce>
// Account-link elements are absent when the user has no ledger accounts yet.
const accountSelect = document.getElementById('goalAccountSelect');
const accountList = document.getElementById('goalAccountList');
const currentInput = document.getElementById('goalCurrent');
const ongoingInput = document.getElementById('goalOngoing');
const dateFields = document.getElementById('goalDateFields');
const startInput = document.getElementById('goalStart');
const targetDateInput = document.getElementById('goalDate');

// An ongoing goal posts neither date: the mode is the absence of target_date,
// exactly as the column stores it, so there is no flag for the two to disagree
// about. started_on is preserved server-side from the stored row.
//
// `required` must come off with the field, not just d-none. The modal form rule's
// whole premise is that nothing is prevented ahead of the browser's own
// constraint validation — a required control that is hidden but still enabled
// makes the form permanently un-submittable ("An invalid form control is not
// focusable"), the submit event never fires, modal-form.js never runs, and Save
// reads as dead. Disabled controls are omitted from FormData natively, which is
// what keeps the ongoing payload free of both dates.
function syncGoalDateFields() {
    const ongoing = ongoingInput.checked;
    dateFields.classList.toggle('d-none', ongoing);
    targetDateInput.required = !ongoing;
    targetDateInput.disabled = ongoing;
    startInput.disabled = ongoing;
}

ongoingInput.addEventListener('change', syncGoalDateFields);

// ---------------------------------------------------------------- derived target
//
// The source picker recommends a figure; #goalTarget is still what gets stored,
// and stays editable throughout — the recompute-don't-drive decision, in the one
// place a user meets it. See the derived-target rule in docs/savings-goal-rules.md.
const sourceSelect = document.getElementById('goalSource');
const sourceHelp = document.getElementById('goalSourceHelp');
const estimateBox = document.getElementById('goalEstimate');
const cautionBox = document.getElementById('goalCaution');
const cautionText = document.getElementById('goalCautionText');
const cautionDateBtn = document.getElementById('goalCautionDate');
const paramBlocks = [...document.querySelectorAll('[data-goal-params]')];
const budgetLineSelect = document.getElementById('goalBudgetLine');
const budgetCategoryField = document.getElementById('goalBudgetCategory');
const budgetGroupField = document.getElementById('goalBudgetGroup');
const monthsInput = document.getElementById('goalMonths');
const groupsSelect = document.getElementById('goalGroups');
const cushionInput = document.getElementById('goalCushion');
const holdMonthInput = document.getElementById('goalHoldMonth');
const skipTaxRow = document.getElementById('goalSkipTaxRow');
const skipTaxInput = document.getElementById('goalSkipTax');
const taxFigure = document.getElementById('goalTaxFigure');
const monthFigure = document.getElementById('goalMonthFigure');
const holdFactors = document.getElementById('goalHoldFactors');

// Level 2's facts, from the estimate response. Listed under the checkbox and
// never acted on: the choice is the reader's (App\Support\EmergencyFundFactors).
function renderLadder(ladder) {
    holdFactors.replaceChildren();
    holdFactors.classList.add('d-none');
    monthFigure.textContent = '';
    if (!ladder) return;

    monthFigure.textContent = ` (${ladder.month.toLocaleString(undefined, { style: 'currency', currency: 'USD' })})`;
    if (ladder.factors.length) {
        const intro = document.createElement('p');
        intro.className = 'mb-1';
        intro.textContent = 'From your own figures, things that point toward holding a month:';
        const list = document.createElement('ul');
        list.className = 'mb-0';
        ladder.factors.forEach((text) => {
            const item = document.createElement('li');
            item.textContent = text;
            list.append(item);
        });
        holdFactors.append(intro, list);
        holdFactors.classList.remove('d-none');
    }
}

// Disabled as well as hidden when the figure holds no income tax, so a choice
// the reader was never shown is not saved for them.
function renderIncomeTax(tax) {
    skipTaxRow.classList.toggle('d-none', !tax);
    skipTaxInput.disabled = !tax;
    taxFigure.textContent = tax
        ? ` (${tax.monthly.toLocaleString(undefined, { style: 'currency', currency: 'USD' })} a month, from ${tax.names.join(', ')})`
        : '';
}
const debtsSelect = document.getElementById('goalDebts');
const billSelect = document.getElementById('goalBill');
const scenarioSelect = document.getElementById('goalScenario');

// Only the chosen source's controls are enabled. Disabled controls are omitted
// from FormData natively, which is what keeps another source's parameters out of
// the payload without a server-side filter — the ongoing-dates trick.
function syncGoalSourceFields(writeAmount = true) {
    const chosen = sourceSelect.value;
    paramBlocks.forEach((block) => {
        const active = block.dataset.goalParams === chosen;
        block.classList.toggle('d-none', !active);
        block.querySelectorAll('input, select').forEach((field) => {
            // The budget line's two hidden fields are driven by its own select,
            // which is the only thing allowed to enable one of them.
            if (field === budgetCategoryField || field === budgetGroupField) return;
            field.disabled = !active;
        });
    });
    // Asked again once the estimate answers. Until then only a choice already
    // saved on this goal is posted, since it is the only one the reader made.
    renderIncomeTax(null);
    skipTaxInput.disabled = chosen !== 'months_of_expenses' || skipTaxRow.dataset.stored !== '1';
    const option = sourceSelect.selectedOptions[0];
    sourceHelp.textContent = chosen ? (option?.dataset.description || '') : '';
    if (chosen === 'annual_budget') syncBudgetLineFields();
    refreshEstimate(writeAmount);
}

// One select, two fields: `grp:Insurance` and `cat:12` say which of the pair the
// server should read, and the other is disabled so its empty string cannot
// satisfy the required_without on the one that matters.
function syncBudgetLineFields() {
    const [kind, ...rest] = (budgetLineSelect.value || '').split(':');
    const value = rest.join(':');
    budgetCategoryField.disabled = kind !== 'cat';
    budgetGroupField.disabled = kind !== 'grp';
    budgetCategoryField.value = kind === 'cat' ? value : '';
    budgetGroupField.value = kind === 'grp' ? value : '';
}

let estimateToken = 0;

// Cleared on every path out of refreshEstimate — no source, an error, an
// unavailable recipe, or a source with nothing to say. A caution left standing
// from a previous selection would be a warning about debts the reader is no
// longer looking at, which is worse than none.
function clearCaution() {
    cautionBox.classList.add('d-none');
    cautionBox.classList.remove('alert-warning', 'alert-info');
    cautionDateBtn.classList.add('d-none');
    cautionText.textContent = '';
}

function renderCaution(caution) {
    if (!caution) {
        clearCaution();
        return;
    }

    clearCaution();
    cautionBox.classList.remove('d-none');
    cautionBox.classList.add(caution.level === 'adverse' ? 'alert-warning' : 'alert-info');
    cautionText.textContent = caution.text;

    // Offered, never written: the date is the whole point of the favorable
    // case, but filling a field the reader did not ask for is the same
    // overreach as overwriting a target they rounded.
    if (caution.suggested_date) {
        // Labeled with the same readable date the sentence uses; the ISO value
        // rides along in the dataset, because that is what the date input takes.
        cautionDateBtn.textContent = `Set the target date to ${caution.suggested_date_label}`;
        cautionDateBtn.dataset.date = caution.suggested_date;
        cautionDateBtn.classList.remove('d-none');
    }
}

cautionDateBtn.addEventListener('click', () => {
    // An ongoing goal has no date field to write to, so taking the offer is
    // also what turns the deadline back on — the promo end date *is* a deadline,
    // and a goal racing one is not ongoing by definition.
    if (ongoingInput.checked) {
        ongoingInput.checked = false;
        syncGoalDateFields();
    }
    targetDateInput.value = cautionDateBtn.dataset.date;
});

// Seeds only — this never writes. The figure is committed by saving the goal,
// which is what keeps one recipe from being computed here and another stored.
async function refreshEstimate(writeAmount = true) {
    const chosen = sourceSelect.value;
    if (!chosen) {
        estimateBox.classList.add('d-none');
        clearCaution();
        renderLadder(null);
        return;
    }

    const params = new URLSearchParams({ target_source: chosen });
    if (chosen === 'months_of_expenses') {
        params.set('target_params[months]', monthsInput.value || '6');
        [...(groupsSelect?.selectedOptions || [])].forEach(
            (option, i) => params.set(`target_params[groups][${i}]`, option.value),
        );
        if (skipTaxInput.checked) params.set('target_params[skip_income_tax]', '1');
    } else if (chosen === 'annual_budget') {
        if (budgetCategoryField.value) params.set('target_params[category_id]', budgetCategoryField.value);
        if (budgetGroupField.value) params.set('target_params[group_name]', budgetGroupField.value);
    } else if (chosen === 'next_bill') {
        if (billSelect.value) params.set('target_params[bill_id]', billSelect.value);
    } else if (chosen === 'debt_balances') {
        [...(debtsSelect?.selectedOptions || [])].forEach(
            (option, i) => params.set(`target_params[debt_ids][${i}]`, option.value),
        );
    } else if (chosen === 'insurance_gap') {
        if (scenarioSelect?.value) params.set('target_params[scenario_id]', scenarioSelect.value);
    }

    // Last request wins: the month spinner fires on every keystroke and the
    // replies can land out of order.
    const token = ++estimateToken;
    let result;
    try {
        result = await window.apiFetch(`{{ route('savings-goals.target-estimate') }}?${params}`);
    } catch (err) {
        if (token === estimateToken) {
            estimateBox.classList.add('d-none');
            clearCaution();
        }
        return;
    }
    if (token !== estimateToken) return;

    renderIncomeTax(result.income_tax);
    estimateBox.classList.remove('d-none');
    estimateBox.classList.toggle('alert-warning', !result.available);
    estimateBox.classList.toggle('alert-secondary', result.available);

    if (!result.available) {
        estimateBox.textContent = result.reason;
        clearCaution();
        renderLadder(null);
        return;
    }

    renderLadder(result.ladder);

    const money = (value) => value.toLocaleString(undefined, { style: 'currency', currency: 'USD' });
    const note = result.source_note ? `, ${result.source_note}` : '';
    estimateBox.textContent =
        `${money(result.amount)} — ${money(result.basis)} ${result.basis_noun}${note}.`;

    // Filled in rather than forced: the field stays editable, and a user who
    // rounds the suggestion has not made their goal stale. Deliberately skipped
    // when an existing goal opens — the stored target is the one the user chose,
    // and overwriting it on open would silently spend the rounding they did.
    if (writeAmount) {
        document.getElementById('goalTarget').value = result.amount.toFixed(2);
        // Picking a bill is picking its date, unless the goal has none.
        if (result.due_on && !ongoingInput.checked) targetDateInput.value = result.due_on;
    }

    renderCaution(result.caution);
}

sourceSelect.addEventListener('change', syncGoalSourceFields);
monthsInput.addEventListener('input', refreshEstimate);
groupsSelect?.addEventListener('change', refreshEstimate);
skipTaxInput.addEventListener('change', refreshEstimate);
debtsSelect?.addEventListener('change', refreshEstimate);
scenarioSelect?.addEventListener('change', refreshEstimate);
billSelect.addEventListener('change', refreshEstimate);
budgetLineSelect.addEventListener('change', () => {
    syncBudgetLineFields();
    refreshEstimate();
});

let manualAmount = '0'; // what "Saved so far" reverts to when the last account is unlinked

function syncCurrentField() {
    const items = accountList ? [...accountList.children] : [];
    const linked = items.length > 0;
    if (linked && !currentInput.disabled) {
        manualAmount = currentInput.value;
    }
    currentInput.disabled = linked;
    currentInput.required = !linked;
    currentInput.value = linked
        ? items.reduce((sum, item) => sum + parseFloat(item.dataset.balance), 0).toFixed(2)
        : manualAmount;
}

function linkAccount(id) {
    const option = accountSelect.querySelector(`option[value="${CSS.escape(id)}"]`);
    if (!option || option.hidden) return;
    option.hidden = true;

    const item = document.createElement('li');
    item.className = 'goal-account-row d-flex justify-content-between align-items-center py-1';
    item.dataset.balance = option.dataset.balance;
    item.innerHTML = '<span></span><input type="hidden" name="account_ids[]">'
        + '<button type="button" class="btn btn-link btn-sm text-danger p-0">Unlink</button>';
    item.querySelector('span').textContent = option.textContent.trim();
    item.querySelector('input').value = id;
    item.querySelector('button').addEventListener('click', () => {
        option.hidden = false;
        item.remove();
        syncCurrentField();
    });
    accountList.append(item);
    syncCurrentField();
}

if (accountSelect) {
    document.getElementById('goalAccountAdd').addEventListener('click', () => {
        if (accountSelect.value) {
            linkAccount(accountSelect.value);
            accountSelect.value = '';
        }
    });
}

document.getElementById('goalModal').addEventListener('show.bs.modal', (e) => {
    const trigger = e.relatedTarget;
    const form = document.getElementById('goalForm');
    const isEdit = trigger.dataset.mode === 'edit';
    document.getElementById('goalModalTitle').textContent = isEdit ? 'Edit Goal' : 'New Goal';
    document.getElementById('goalMethod').value = isEdit ? 'PUT' : 'POST';
    form.action = isEdit ? `/savings-goals/${trigger.dataset.id}` : '{{ route('savings-goals.store') }}';
    // Filled in for the debt the reader came to save for, the first time only.
    const seed = { name: trigger.dataset.seedName, date: trigger.dataset.seedDate, debt: trigger.dataset.seedDebt };
    ['seedName', 'seedDate', 'seedDebt'].forEach((key) => delete trigger.dataset[key]);
    document.getElementById('goalName').value = isEdit ? trigger.dataset.name : (seed.name || '');
    document.getElementById('goalTarget').value = isEdit ? trigger.dataset.target : '';
    document.getElementById('goalDate').value = isEdit ? (trigger.dataset.date || '') : (seed.date || '');
    document.getElementById('goalStart').value = isEdit ? trigger.dataset.start : '';
    ongoingInput.checked = isEdit && trigger.dataset.ongoing === '1';
    syncGoalDateFields();
    sourceSelect.value = isEdit ? (trigger.dataset.source || '') : (seed.debt ? 'debt_balances' : '');
    monthsInput.value = isEdit ? (trigger.dataset.months || '6') : '6';
    cushionInput.value = isEdit ? (trigger.dataset.cushion || '') : '';
    holdMonthInput.checked = isEdit && trigger.dataset.holdMonth === '1';
    skipTaxRow.dataset.stored = isEdit ? (trigger.dataset.skipTax || '') : '';
    skipTaxInput.checked = isEdit
        ? trigger.dataset.skipTax === '1' || (!trigger.dataset.source && skipTaxRow.dataset.default === '1')
        : skipTaxRow.dataset.default === '1';
    if (groupsSelect) {
        const chosen = (isEdit ? trigger.dataset.groups || '' : '').split('|').filter(Boolean);
        [...groupsSelect.options].forEach((option) => {
            option.selected = chosen.includes(option.value);
        });
    }
    budgetLineSelect.value = isEdit && trigger.dataset.category
        ? `cat:${trigger.dataset.category}`
        : (isEdit && trigger.dataset.groupName ? `grp:${trigger.dataset.groupName}` : '');
    if (debtsSelect) {
        const chosen = (isEdit ? trigger.dataset.debts || '' : seed.debt || '').split(',').filter(Boolean);
        [...debtsSelect.options].forEach((option) => {
            option.selected = chosen.includes(option.value);
        });
    }
    billSelect.value = isEdit ? (trigger.dataset.bill || '') : '';
    if (scenarioSelect) scenarioSelect.value = isEdit ? (trigger.dataset.scenario || '') : '';
    // false: an existing goal keeps the target it was saved with. A drift the
    // recipe has since developed is the card's alert to report, not something to
    // apply behind the reader's back while they edit the name.
    syncGoalSourceFields(!isEdit);
    manualAmount = isEdit ? trigger.dataset.current : '0';
    currentInput.disabled = false;
    currentInput.value = manualAmount;
    if (accountSelect) {
        accountList.replaceChildren();
        accountSelect.value = '';
        [...accountSelect.options].forEach((option) => { option.hidden = false; });
        if (isEdit) {
            (trigger.dataset.accounts || '').split(',').filter(Boolean).forEach(linkAccount);
        }
    }
    syncCurrentField();
    const funding = document.getElementById('goalFunding');
    if (funding) funding.value = isEdit ? (trigger.dataset.funding || '') : '';
});
</script>
@endpush
