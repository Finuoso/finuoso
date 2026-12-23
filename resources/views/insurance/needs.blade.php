@extends('layouts.app')

@section('title', 'Finuoso: ' . $scenario->name . ' Needs Analysis')

{{-- Matches its sibling tabs — see the note on the Overview. This is the tab that
     actually wants the width; the other two carry it so the strip does not move. --}}
@section('main-class', 'container-fluid container-cards')

@section('content')
@include('insurance.partials._scenario-header')

<x-flash-errors />

{{-- Before the guided setup, which reads the answers: it leaves out rows about
     people the reader does not have. --}}
@if ($lineItems->isEmpty())
    <x-situation-ask id="askHousehold" title="Your household"
        :facts="[\App\Situation\SituationFact::Partner, \App\Situation\SituationFact::Children]">
        Who would need looking after? Say whether you have a partner or children, and the guided setup asks only about them.
    </x-situation-ask>
@endif

@php($itemsById = $lineItems->keyBy('id'))
{{-- No back-link and no "Results ↓": this is a tab, so the strip above carries
     both trips. The header is now just a title and the page's own action, which
     is also what stops it stacking into three rows on a phone. --}}
<div class="card mb-4">
    <div class="card-header section-head">
        {{-- The aside goes below sm: on a phone the year headings say it, and it
             was what wrapped the title onto a second and third line. --}}
        <span>Needs Analysis <span class="text-muted d-none d-sm-inline">(one column per year of the plan)</span></span>
        {{-- Paired so the zoom control does not land in the middle of the header's
             justify-content-between. --}}
        <div class="d-flex align-items-center gap-2">
            {{-- Only once there is a receipt to show: an empty scenario's need is
                 nothing, and the explainer answers null for it. Whether the link
                 appears is the caller's business — see x-explain-link. The year
                 is left to the explainer, which opens on the current one. --}}
            @if ($lineItems->isNotEmpty())
                <x-explain-link key="insurance.needed" :params="['scenario' => $scenario->id]" collapse="md" class="me-1" />
            @endif
            <x-grid-zoom />
            {{-- The guided setup, offered here too rather than only on the empty
                 state: a scenario built one row at a time is exactly the one most
                 likely to be missing a whole kind, and this is a second pass over
                 the five rather than a first-run-only flow. Outranked by Add Line
                 Item once there is a grid, hence the outline treatment. Below sm
                 the pair is one Add and a chooser (the action chooser rule). --}}
            <x-action-chooser id="needsAddChooser" collapse="sm" title="Add to the needs analysis" :actions="[
                [
                    'label' => 'Add common items',
                    'description' => 'The guided setup: it walks the five kinds of line item and fills in what it can from your debts, accounts and budget.',
                    'href' => route('insurance.wizard.start', $scenario->id),
                ],
                [
                    'label' => 'Add Line Item',
                    'description' => 'One row you already know: a cost at death, a debt, an ongoing cost, an asset or an income.',
                    'modal' => '#itemModal',
                    'primary' => true,
                    'attrs' => ['data-mode' => 'new'],
                ],
            ]" />
        </div>
    </div>
    <div class="card-body p-0">
        @if ($lineItems->isEmpty())
            {{-- A real call to action rather than one grey sentence. The hard
                 part of a needs analysis is knowing which rows belong, which is
                 what the guided setup exists to answer — so it leads, and adding
                 a row by hand stays available beside it for someone who already
                 knows what they want. --}}
            <div class="text-center my-4 px-3">
                <p class="mb-1 fw-semibold">Nothing here yet.</p>
                <p class="text-muted mb-3">The need is built from five kinds of thing: costs at
                    death, liabilities, ongoing costs, assets, and the survivor's own income.
                    The guided setup takes them one at a time and fills in what it can from your
                    debts, accounts and budget.</p>
                <div class="d-flex flex-wrap justify-content-center align-items-center gap-2">
                    <a class="btn btn-primary"
                       href="{{ route('insurance.wizard.start', $scenario->id) }}">Set this up</a>
                    <button type="button" class="btn btn-outline-secondary" data-bs-toggle="modal"
                            data-bs-target="#itemModal" data-mode="new">Add one myself</button>
                    <x-help-link key="insurance-needs-analysis" label="How it works" />
                </div>
            </div>
        @else
            {{-- sticky-head: one column per horizon year, so a row scrolled past the
                 heading row is forty unlabelled figures. Same opt-in the worksheet and
                 the report take — see the sticky-header rule. --}}
            <div class="table-responsive text-nowrap zoomable-grid sticky-head">
                <table class="table table-sm table-bordered mb-0 insurance-grid">
                    <thead>
                        <tr>
                            <th scope="col" class="sticky-col">Line item</th>
                            @foreach ($projection['years'] as $year)
                                <th scope="col" class="text-end">{{ $year }}</th>
                            @endforeach
                        </tr>
                    </thead>
                    {{-- One tbody per kind. A row is reordered by dragging its handle,
                         and only within its own section: the projector always groups
                         by kind, so a position means something only inside one. A
                         tbody per section is what keeps a drag from leaving it. --}}
                    @php($currentKind = null)
                    @foreach ($projection['rows'] as $row)
                        @php($item = $itemsById[$row['id']])
                        @if ($row['kind'] !== $currentKind)
                            @if ($currentKind !== null)
                    </tbody>
                            @endif
                            @php($currentKind = $row['kind'])
                    <tbody data-kind="{{ $currentKind }}">
                            <tr class="table-light">
                                <td colspan="{{ count($projection['years']) + 1 }}" class="fw-bold">
                                    <span class="section-heading">{{ \App\Enums\InsuranceLineItemKind::from($currentKind)->sectionHeading() }}</span>
                                </td>
                            </tr>
                        @endif
                        <tr class="line-item-row" data-item-id="{{ $item->id }}">
                            {{-- The row opens this item (see the delegated handler in the
                                 script below); the button is what carries its data and
                                 keeps the control keyboard-reachable. --}}
                            <td class="sticky-col">
                                {{-- A flex span rather than flexing the cell: the cell is
                                     `position: sticky` and has to stay a table-cell for the
                                     frozen column to line up with its heading. --}}
                                <span class="item-name-cell">
                                <span class="drag-handle" aria-hidden="true" title="Drag to reorder"></span>
                                <button type="button" class="item-name-btn"
                                        id="itemBtn{{ $item->id }}"
                                        title="Edit {{ $row['name'] }}"
                                        data-bs-toggle="modal" data-bs-target="#itemModal"
                                        data-mode="edit"
                                        data-id="{{ $item->id }}"
                                        data-name="{{ $item->name }}"
                                        data-kind="{{ $item->kind->value }}"
                                        data-base="{{ $item->base_amount }}"
                                        data-linked-value="{{ $item->isLinked() && ! $row['link_broken']
                                            ? number_format($row['values'][$projection['years'][0]], 2, '.', '')
                                            : '' }}"
                                        data-growth="{{ $item->growth_pct }}"
                                        data-apr="{{ $item->apr_pct }}"
                                        data-monthly="{{ $item->monthly_payment }}"
                                        data-withdrawal="{{ $item->withdrawal_pct }}"
                                        data-start-year="{{ $item->start_year }}"
                                        data-end-year="{{ $item->end_year }}"
                                        data-link="{{ $item->linked_type === null ? '' : ($item->linked_type->requiresId() ? $item->linked_type->value.':'.$item->linked_id : $item->linked_type->value) }}"
                                        data-note="{{ $item->note }}">
                                    {{ $row['name'] }}
                                    @if ($item->isLinked())
                                        <span title="Linked: {{ $item->linked_type->label() }}">&#128279;</span>
                                    @endif
                                    @if ($row['link_broken'])
                                        {{-- Two ways to be broken now: the linked record is gone,
                                             or the link is one this kind may not draw from (a row
                                             saved before the link matrix). Both fall back the same
                                             way, so they read the same way. --}}
                                        <span class="text-warning" title="This link no longer applies to this kind, or its record is gone — using base amount × growth instead. Edit the row to re-point it.">&#9888;</span>
                                    @endif
                                </button>
                                {{-- Outside the name button, not inside it: a note badge is
                                     itself a button now, and a nested one is invalid markup
                                     whose click the item modal's toggle would swallow. The
                                     row-level handler below already passes clicks on any
                                     button straight through. --}}
                                <x-note-badge :note="$item->note"
                                              edit="#itemBtn{{ $item->id }}"
                                              :label="'note for '.$row['name']" />
                                </span>
                            </td>
                            @foreach ($projection['years'] as $year)
                                @php($isOverride = $row['sources'][$year] === 'override')
                                @php($note = $row['notes'][$year] ?? null)
                                @php($formatted = number_format($row['values'][$year], 2, '.', ''))
                                {{-- Outside its year window the row does not apply, so the cell
                                     offers no editor and no note button: there is nothing to
                                     override in a year this row is not counted in. An em dash
                                     rather than $0.00, which would read as "counted, and zero". --}}
                                @if ($row['sources'][$year] === 'out_of_window')
                                    <td class="text-center text-body-tertiary out-of-window"
                                        title="{{ $row['name'] }} does not apply in {{ $year }}">&mdash;</td>
                                    @continue
                                @endif
                                <td class="position-relative">
                                    <input type="text" inputmode="decimal"
                                           @class(['form-control', 'currency-input', 'override' => $isOverride, 'projected' => ! $isOverride])
                                           data-item="{{ $row['id'] }}" data-year="{{ $year }}"
                                           value="{{ $isOverride ? $formatted : '' }}"
                                           @unless ($isOverride) placeholder="{{ $formatted }}" @endunless
                                           @if ($note !== null) title="{{ $note }}" @endif
                                           aria-label="{{ $row['name'] }} in {{ $year }}">
                                    {{-- data-note-popover unconditionally: with no note the
                                         module falls through to the click handler below, so
                                         adding one is still a single click. The note stays in
                                         the input's title — that is the cell's own hint, and
                                         the input is not a popover trigger. .has-note keeps the
                                         icon showing — teal, the note-badge convention — once it
                                         holds a note, in place of a separate dot indicator. --}}
                                    <button type="button" @class(['cell-note-btn', 'has-note' => $note !== null]) data-note-popover
                                            data-note="{{ $note }}"
                                            data-item="{{ $row['id'] }}" data-year="{{ $year }}"
                                            data-item-name="{{ $row['name'] }}"
                                            aria-expanded="false"
                                            aria-label="{{ $note !== null ? 'Show note' : 'Add note' }} for {{ $row['name'] }} in {{ $year }}"><x-icon-notepad /></button>
                                </td>
                            @endforeach
                        </tr>
                    @endforeach
                    @if ($currentKind !== null)
                    </tbody>
                    @endif
                    <tfoot class="table-group-divider">
                        @foreach (\App\Enums\InsuranceLineItemKind::cases() as $kind)
                            <tr class="table-secondary">
                                <td class="sticky-col">{{ $kind->totalLabel() }}</td>
                                @foreach ($projection['years'] as $year)
                                    <td class="text-end" data-total="{{ $kind->value }}" data-year="{{ $year }}">
                                        {{ Illuminate\Support\Number::currency($projection['totals'][$kind->value][$year]) }}
                                    </td>
                                @endforeach
                            </tr>
                        @endforeach
                        <tr class="table-secondary fw-bold">
                            <td class="sticky-col">Insurance needed</td>
                            @foreach ($projection['years'] as $year)
                                <td class="text-end" data-total="insurance_needed" data-year="{{ $year }}">
                                    {{ Illuminate\Support\Number::currency($projection['insurance_needed'][$year]) }}
                                </td>
                            @endforeach
                        </tr>
                        {{-- The same need with the recurring years undiscounted, in
                             the dollars they will be spent in. Context, not a figure
                             to compare with coverage, so it is not bold. --}}
                        <tr class="table-secondary">
                            <td class="sticky-col">&hellip; in future dollars</td>
                            @foreach ($projection['years'] as $year)
                                <td class="text-end text-body-secondary" data-total="insurance_needed_future" data-year="{{ $year }}">
                                    {{ Illuminate\Support\Number::currency($projection['insurance_needed_future'][$year]) }}
                                </td>
                            @endforeach
                        </tr>
                        <tr class="table-secondary">
                            <td class="sticky-col">Coverage &mdash; {{ $projection['summary']['insured_name'] ?? 'no insured' }}, {{ $projection['summary']['active_plan_name'] ?? 'no active plan' }}</td>
                            @foreach ($projection['years'] as $year)
                                <td class="text-end" data-total="coverage" data-year="{{ $year }}">
                                    {{ Illuminate\Support\Number::currency($projection['coverage'][$year]) }}
                                </td>
                            @endforeach
                        </tr>
                        <tr class="table-secondary fw-bold">
                            <td class="sticky-col">Gap &mdash; {{ $projection['summary']['insured_name'] ?? 'no insured' }}, {{ $projection['summary']['active_plan_name'] ?? 'no active plan' }}</td>
                            @foreach ($projection['years'] as $year)
                                <td class="text-end {{ $projection['gap'][$year] > 0 ? 'text-danger' : 'text-success' }}"
                                    data-total="gap" data-year="{{ $year }}">
                                    {{ Illuminate\Support\Number::currency($projection['gap'][$year]) }}
                                </td>
                            @endforeach
                        </tr>
                    </tfoot>
                </table>
            </div>
        @endif
    </div>
</div>

{{-- Line item create/edit modal. The kind a new item opens on is declared once,
     here: the help text under the picker renders from it and the script selects
     it, so the two cannot disagree. --}}
@php($defaultItemKind = \App\Enums\InsuranceLineItemKind::CostAtDeath)
<div class="modal fade" id="itemModal" tabindex="-1" aria-hidden="true" data-bs-backdrop="static">
    <div class="modal-dialog modal-dialog-centered">
        <form class="modal-content" method="post" data-modal-form id="itemForm" action="{{ route('insurance.items.store', $scenario) }}">
            @csrf
            <input type="hidden" name="_method" id="itemMethod" value="POST">
            <input type="hidden" name="linked_type" id="itemLinkedType">
            <input type="hidden" name="linked_id" id="itemLinkedId">
            <div class="modal-header">
                <h5 class="modal-title" id="itemModalTitle">Add Line Item</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body">
                <div class="mb-3">
                    <label class="form-label fw-bold" for="itemName">Name</label>
                    <input type="text" class="form-control" id="itemName" name="name" maxlength="60" required>
                </div>
                <div class="mb-3">
                    <label class="form-label fw-bold" for="itemKind">Kind</label>
                    <select class="form-select" id="itemKind" name="kind" required>
                        @foreach (\App\Enums\InsuranceLineItemKind::cases() as $kind)
                            <option value="{{ $kind->value }}"
                                data-description="{{ $kind->description() }}"
                                data-effect="{{ $kind->effect() }}">{{ $kind->label() }}</option>
                        @endforeach
                    </select>
                    {{-- Both lines are swapped by syncItemFields() from the selected option's
                         data-*. Rendered here for the kind show.bs.modal selects for a new item,
                         so the modal is never briefly wrong. --}}
                    <div class="form-text" id="itemKindHelp">{{ $defaultItemKind->description() }}</div>
                    <div class="form-text mb-0" id="itemKindEffect">{{ $defaultItemKind->effect() }}</div>
                </div>
                <div class="row">
                    <div class="col-7 mb-3">
                        <label class="form-label fw-bold" for="itemBase" id="itemBaseLabel">Amount in first year</label>
                        <div class="input-group"><span class="input-group-text">$</span>
                            <input type="text" inputmode="decimal" class="form-control money-input" id="itemBase" name="base_amount" value="0" required></div>
                        <div class="form-text d-none" id="itemBaseHint">
                            Set by the link below &mdash; edit it there, or unlink to type a figure.
                        </div>
                    </div>
                    <div class="col-5 mb-3" id="itemGrowthField">
                        <label class="form-label fw-bold" for="itemGrowth">Growth %/yr
                            <span class="text-muted fw-normal">(optional)</span></label>
                        <input type="number" step="0.0001" min="-50" max="50" class="form-control" id="itemGrowth" name="growth_pct" value="{{ \App\Models\InsuranceLineItem::DEFAULT_GROWTH_PCT }}"
                               data-default="{{ \App\Models\InsuranceLineItem::DEFAULT_GROWTH_PCT }}">
                    </div>
                </div>
                <div class="row d-none" id="itemAmortFields">
                    <div class="col-12 col-sm-5 mb-3">
                        <label class="form-label fw-bold" for="itemApr">Interest APR %
                            <span class="text-muted fw-normal">(optional)</span></label>
                        <input type="number" step="0.0001" min="0" max="100" class="form-control" id="itemApr" name="apr_pct">
                    </div>
                    <div class="col-12 col-sm-7 mb-3">
                        <label class="form-label fw-bold" for="itemMonthly">Monthly payment
                            <span class="text-muted fw-normal">(optional)</span></label>
                        <div class="input-group"><span class="input-group-text">$</span>
                            <input type="text" inputmode="decimal" class="form-control money-input" id="itemMonthly" name="monthly_payment"></div>
                    </div>
                    <div class="form-text mt-0 mb-3">
                        Amortizes the balance to a Jan-1 payoff schedule, like a debt-advisor
                        account. Leave both blank to carry the balance flat.
                    </div>
                </div>
                {{-- Which sources a kind may draw from is the link matrix's answer,
                     carried onto each option as data-kinds so syncItemFields() can
                     filter with one loop and a fifth link case never touches the JS.
                     An account option intersects the matrix with what its *type* can
                     be: a credit card is a liability, a savings account an asset, and
                     an Other account either, since a HELOC and a brokerage account are
                     typed the same. --}}
                {{-- Inline php() directives, never a php/endphp block: this file uses
                     the inline form throughout, and Blade's block regex matches from
                     the first inline one to the block's terminator, swallowing the page
                     between them into a single PHP tag. (Directive names are written
                     here without their @ for the same reason component names are —
                     Blade compiles them before it strips comments.) --}}
                @php($accountLink = \App\Enums\InsuranceLineItemLink::Account)
                @php($kindList = fn (array $kinds) => implode(' ', array_map(fn ($k) => $k->value, $kinds)))
                @php($accountKinds = fn ($account) => $kindList(array_values(array_filter(
                    $accountLink->kinds(),
                    fn ($kind) => $kind === \App\Enums\InsuranceLineItemKind::Asset
                        ? $account->type->canBeAsset()
                        : $account->type->canBeOwed(),
                ))))
                <div class="mb-3">
                    <label class="form-label fw-bold" for="itemLink">Linked to
                        <span class="text-muted fw-normal">(optional)</span></label>
                    <select class="form-select" id="itemLink">
                        <option value="" id="itemLinkNone" data-kinds="{{ $kindList(\App\Enums\InsuranceLineItemKind::cases()) }}"
                            data-description="">Nothing — use amount × growth</option>
                        @foreach ([\App\Enums\InsuranceLineItemLink::RetirementTotal, \App\Enums\InsuranceLineItemLink::RetirementIncome] as $link)
                            @if ($retirementPlan !== null)
                                <option value="{{ $link->value }}"
                                    data-kinds="{{ $kindList($link->kinds()) }}"
                                    data-owns-timing="{{ $link->ownsTiming() ? '1' : '' }}"
                                    data-description="{{ $link->description() }}">{{ $link->label() }}</option>
                            @endif
                        @endforeach
                        @if ($debts->isNotEmpty())
                            <optgroup label="{{ \App\Enums\InsuranceLineItemLink::DebtAccount->label() }}">
                                @foreach ($debts as $debt)
                                    <option value="debt_account:{{ $debt->id }}"
                                        data-kinds="{{ $kindList(\App\Enums\InsuranceLineItemLink::DebtAccount->kinds()) }}"
                                        data-description="{{ \App\Enums\InsuranceLineItemLink::DebtAccount->description() }}">{{ $debt->name }}</option>
                                @endforeach
                            </optgroup>
                        @endif
                        @if ($accounts->isNotEmpty())
                            <optgroup label="{{ $accountLink->label() }}" id="itemLinkAccounts">
                                @foreach ($accounts as $account)
                                    @php($sides = $accountKinds($account))
                                    @if ($sides !== '')
                                        <option value="account:{{ $account->id }}"
                                            data-kinds="{{ $sides }}"
                                            data-description="{{ $accountLink->description() }}">{{ $account->name }} ({{ $account->type->label() }})</option>
                                    @endif
                                @endforeach
                            </optgroup>
                        @endif
                    </select>
                    <div class="form-text" id="itemLinkHelp"></div>
                    <div class="form-text">A linked row follows that record's projection; a typed cell still overrides its own year.</div>
                    <div class="form-text text-warning-emphasis d-none" id="itemRetirementWarning">
                        Count retirement one way or the other — as a balance the family has at death,
                        or as drawdown income they receive each year. Both at once counts it twice.
                    </div>
                </div>
                <div class="mb-3 d-none" id="itemWithdrawalField">
                    <label class="form-label fw-bold" for="itemWithdrawal">Withdrawal %/yr
                        <span class="text-muted fw-normal">(optional)</span></label>
                    <input type="number" step="0.0001" min="0" max="20" class="form-control"
                        id="itemWithdrawal" name="withdrawal_pct" placeholder="4">
                    <div class="form-text">
                        Share of the projected retirement balance drawn each year. Blank uses 4%.
                    </div>
                </div>
                <div class="row" id="itemWindowFields">
                    <div class="col-6 mb-3">
                        <label class="form-label fw-bold" for="itemStartYear">First year
                            <span class="text-muted fw-normal">(optional)</span></label>
                        <input type="number" min="1900" max="2200" class="form-control" id="itemStartYear" name="start_year">
                    </div>
                    <div class="col-6 mb-3">
                        <label class="form-label fw-bold" for="itemEndYear">Last year
                            <span class="text-muted fw-normal">(optional)</span></label>
                        <input type="number" min="1900" max="2200" class="form-control" id="itemEndYear" name="end_year">
                    </div>
                    <div class="form-text mt-0 mb-3">
                        Leave both blank to count this row in every year. Set them to confine it —
                        tuition for four years, childcare until a child leaves home, a benefit that
                        starts at 67.
                    </div>
                </div>
                <div class="mb-3">
                    <label class="form-label fw-bold" for="itemNote">Assumption note
                        <span class="text-muted fw-normal">(optional)</span></label>
                    <textarea class="form-control" id="itemNote" name="note" rows="2" maxlength="2000"></textarea>
                </div>
            </div>
            <div class="modal-footer justify-content-between">
                <button type="button" class="btn btn-outline-danger d-none" id="itemDelete">Delete</button>
                <span>
                    <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
                    <button type="submit" class="btn btn-primary">Save</button>
                </span>
            </div>
        </form>
    </div>
</div>
<form class="d-none" method="post" id="itemDeleteForm">@csrf @method('DELETE')</form>

{{-- Cell note modal --}}
<div class="modal fade" id="noteModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content">
            <div class="modal-header">
                <h5 class="modal-title" id="noteModalTitle">Cell note</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body">
                <textarea class="form-control" id="noteText" rows="3" maxlength="2000"
                          placeholder="e.g. Youngest starts college — tuition only, 4%/yr increases"></textarea>
                <div class="invalid-feedback" id="noteError"></div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
                <button type="button" class="btn btn-primary" id="noteSave">Save note</button>
            </div>
        </div>
    </div>
</div>
@endsection

@push('scripts')
<script type="module" @cspNonce>
const autosave = window.createAutosaveIndicator();

// Repaint every cell and footer total from a fresh projection — one override
// re-bases all the ghosts after it. The headline stats and the chart are not
// here to repaint: they live on the Overview tab, which reloads when you flip
// back to it.
function applyProjection(p) {
    for (const row of p.rows) {
        for (const year of p.years) {
            const input = document.querySelector(`.currency-input[data-item="${row.id}"][data-year="${year}"]`);
            if (!input) continue;
            const isOverride = row.sources[year] === 'override';
            const formatted = row.values[year].toFixed(2);
            if (input !== document.activeElement) {
                input.value = isOverride ? formatted : '';
                input.placeholder = isOverride ? '' : formatted;
            }
            input.classList.toggle('override', isOverride);
            input.classList.toggle('projected', !isOverride);
            const note = row.notes?.[year];
            input.title = note ?? '';
            const noteBtn = input.closest('td').querySelector('.cell-note-btn');
            noteBtn.classList.toggle('has-note', note != null);
            // The note button's own copy, which is what its popover reads.
            noteBtn.dataset.note = note ?? '';
        }
    }
    for (const [key, series] of Object.entries({ ...p.totals,
            insurance_needed: p.insurance_needed, insurance_needed_future: p.insurance_needed_future,
            coverage: p.coverage, gap: p.gap })) {
        for (const year of p.years) {
            const cell = document.querySelector(`[data-total="${key}"][data-year="${year}"]`);
            if (!cell) continue;
            cell.textContent = window.formatMoney(series[year]);
            if (key === 'gap') {
                cell.classList.toggle('text-danger', series[year] > 0);
                cell.classList.toggle('text-success', series[year] <= 0);
            }
        }
    }
}

// The same contract money-cell.js states: the indicator speaks for the save, and
// the repaint is wrapped separately so a bug in applyProjection cannot report a
// write that landed as one that did not.
function repaintProjection(projection) {
    try {
        applyProjection(projection);
    } catch (e) {
        console.error('needs grid: repaint after a successful save failed', e);
    }
}

async function save(itemId, year, body, input = null, onError = null) {
    autosave.begin();
    // Without this the flag defaults to false and end() claims "All changes saved"
    // after a rejected request — the one thing toast.js says is worse than silence.
    let failed = false;
    try {
        const data = await apiFetch(`/insurance-line-items/${itemId}/overrides/${year}`, { method: 'PUT', body });
        repaintProjection(data.projection);
        return data;
    } catch (e) {
        failed = true;
        input?.classList.add('is-invalid');
        onError?.(e);
        console.error('needs grid: save failed', e);
        return null;
    } finally {
        autosave.end({ failed });
    }
}

document.querySelectorAll('.currency-input').forEach((input) => {
    const debouncedSave = debounce(() => {
        const raw = input.value.trim();
        if (raw !== '' && isNaN(parseFloat(raw))) {
            input.classList.add('is-invalid');
            return;
        }
        input.classList.remove('is-invalid');
        save(input.dataset.item, input.dataset.year, { amount: raw === '' ? null : parseFloat(raw) }, input);
    }, 800);

    input.addEventListener('input', () => {
        input.value = window.cleanMoneyValue(input.value);
        debouncedSave();
    });

    input.addEventListener('blur', () => {
        const value = parseFloat(input.value);
        if (!isNaN(value)) input.value = value.toFixed(2);
    });
});

// Cell note modal (shared across the grid)
const noteModalEl = document.getElementById('noteModal');
const noteModal = noteModalEl ? new bootstrap.Modal(noteModalEl) : null;
let noteTarget = null;

document.querySelectorAll('.cell-note-btn').forEach((button) => {
    button.addEventListener('click', () => {
        noteTarget = button;
        const input = button.parentElement.querySelector('.currency-input');
        document.getElementById('noteText').value = input.title || '';
        clearNoteError();
        // Which cell this is, so editing far from the row it belongs to
        // still reads unambiguously: "Note: Mortgage (2025)".
        document.getElementById('noteModalTitle').textContent =
            `Note: ${button.dataset.itemName} (${button.dataset.year})`;
        noteModal.show();
    });
});

// A rejected note keeps the modal open with the server's reason under the
// textarea: hiding it regardless discarded what was typed, and the toast alone
// could not say why.
const noteText = document.getElementById('noteText');
const noteError = document.getElementById('noteError');
function clearNoteError() {
    noteText.classList.remove('is-invalid');
    noteError.textContent = '';
}

document.getElementById('noteSave')?.addEventListener('click', async () => {
    clearNoteError();
    const text = noteText.value.trim();
    const saved = await save(noteTarget.dataset.item, noteTarget.dataset.year, { note: text === '' ? null : text }, null, (e) => {
        noteText.classList.add('is-invalid');
        noteError.textContent = e.errors?.note?.[0] ?? e.message;
    });
    if (saved) noteModal.hide();
});

// Each cell opens whatever it holds, so there is no "edit"/"note" link on every
// row. Clicks that land on a control — a year's amount, its note button, the name
// button itself — are that control's business and pass straight through.
//
// The grid is one column per horizon year, so on a phone swiping it sideways is the
// only way to read it — and a swipe that starts on a row ends as a click on that row.
// Anything that traveled more than a few pixels between press and release was a scroll,
// not a tap, so it does not open anything. The threshold is above a finger's normal
// jitter while pressing and well below a deliberate drag.
// Bound on the table rather than a tbody: there is one tbody per kind section.
const grid = document.querySelector('.insurance-grid');
const TAP_SLOP = 10;
let pressedAt = null;

grid?.addEventListener('pointerdown', (e) => {
    pressedAt = { x: e.clientX, y: e.clientY };
});

grid?.addEventListener('click', (e) => {
    const moved = pressedAt
        && Math.hypot(e.clientX - pressedAt.x, e.clientY - pressedAt.y) > TAP_SLOP;
    pressedAt = null;
    // A keyboard-triggered click reports 0,0 and has no preceding pointerdown, so it
    // falls through with moved === null and still opens the cell.
    if (moved) return;

    // The handle is for dragging; a tap on it that went nowhere is not a request
    // to open the row. Footer and heading rows open nothing either.
    if (e.target.closest('input, button, .drag-handle') || !e.target.closest('tbody')) return;

    // The sticky (line-item) column opens the item; every other cell in the row is
    // a year column and opens that cell's note instead — re-clicking its own note
    // button re-enters the same capture/bubble chain a direct click on it would, so
    // note-popover.js and the #noteModal fallback need no changes of their own.
    const cell = e.target.closest('td');
    if (!cell) return;

    if (cell.classList.contains('sticky-col')) {
        const nameButton = cell.closest('tr')?.querySelector('.item-name-btn');
        if (nameButton) bootstrap.Modal.getOrCreateInstance(document.getElementById('itemModal')).show(nameButton);
        return;
    }

    cell.querySelector('.cell-note-btn')?.click();
});

// Reordering: one Sortable per kind section, so a row cannot be dropped into
// another kind — the projector groups by kind whatever the stored order says.
// On a touch screen a drag waits for a short press, because a swipe that begins
// on a handle is far more often the reader scrolling forty columns sideways.
// A failed save reloads, which puts the rows back where the server has them.
const orderUrl = '{{ route('insurance.items.order', $scenario) }}';
document.querySelectorAll('.insurance-grid tbody[data-kind]').forEach((section) => {
    new Sortable(section, {
        handle: '.drag-handle',
        draggable: '.line-item-row',
        ghostClass: 'sortable-ghost',
        delay: 200,
        delayOnTouchOnly: true,
        onEnd: async (e) => {
            if (e.oldIndex === e.newIndex) return;
            const ids = [...section.querySelectorAll('.line-item-row')].map((row) => Number(row.dataset.itemId));
            autosave.begin();
            let failed = false;
            try {
                await apiFetch(orderUrl, { method: 'PUT', body: { kind: section.dataset.kind, ids } });
            } catch {
                failed = true;
                window.location.reload();
            } finally {
                autosave.end({ failed });
            }
        },
    });
});

// Line item modal — the amount/growth fields reshape per kind: a liability is a
// balance today plus payoff terms (or an account/debt link) and so carries no
// growth rate of its own; everything else, costs at death included, grows.
//
// A cost at death is charged once, in the death year, and *still* has to rise
// with inflation: a funeral costs more in 2045 than in 2026, whichever year the
// death falls in. Non-cumulative and growing are independent — the projector
// already resolves override > series > base×growth for every kind, so an
// override re-bases the chain from that year forward here exactly as it does on
// an ongoing cost.
const itemStoreUrl = '{{ route('insurance.items.store', $scenario) }}';
const itemKind = document.getElementById('itemKind');
const itemLink = document.getElementById('itemLink');

function syncItemFields() {
    const isLiability = itemKind.value === 'liability';

    // Kind decides both the sign and whether a figure is charged once or every
    // year, so the picker says which in the user's own terms. The copy rides on
    // the options themselves — InsuranceLineItemKind owns both strings, and
    // effect() derives its line from isCumulative()/isSubtracted(), so nothing
    // here can drift from the projector.
    const kindOption = itemKind.selectedOptions[0];
    document.getElementById('itemKindHelp').textContent = kindOption?.dataset.description ?? '';
    document.getElementById('itemKindEffect').textContent = kindOption?.dataset.effect ?? '';

    // Which sources this kind may draw from, straight off each option's
    // data-kinds — the link matrix, rendered into the markup. One loop, so a
    // new link case is an enum change and nothing here. Hiding *and* disabling,
    // because a hidden option is still selectable by keyboard in some browsers.
    let selectionSurvives = false;
    itemLink.querySelectorAll('option').forEach((option) => {
        const serves = (option.dataset.kinds || '').split(' ').includes(itemKind.value);
        option.hidden = option.disabled = !serves;
        if (serves && option.value === itemLink.value) selectionSurvives = true;
    });
    // An optgroup whose every option went away is a stray label.
    itemLink.querySelectorAll('optgroup').forEach((group) => {
        const anyLeft = [...group.querySelectorAll('option')].some((o) => !o.hidden);
        group.hidden = group.disabled = !anyLeft;
    });
    if (!selectionSurvives) itemLink.value = '';

    const linkOption = itemLink.selectedOptions[0];
    document.getElementById('itemLinkHelp').textContent = linkOption?.dataset.description ?? '';

    // Retirement counted as a balance and as income at once is the same money
    // twice, so the two links warn about each other rather than one being hidden
    // — either is legitimate on its own.
    document.getElementById('itemRetirementWarning').classList.toggle(
        'd-none', !itemLink.value.startsWith('retirement_'),
    );

    document.getElementById('itemWithdrawalField').classList.toggle(
        'd-none', itemLink.value !== 'retirement_income',
    );

    // A link that owns its timing already says when the row starts; showing a
    // window beside it would offer a second answer to the same question.
    document.getElementById('itemWindowFields').classList.toggle(
        'd-none', linkOption?.dataset.ownsTiming === '1',
    );

    document.getElementById('itemBaseLabel').textContent =
        isLiability ? 'Balance today' : 'Amount in first year';
    document.getElementById('itemLinkNone').textContent = isLiability
        ? 'Nothing — amortize from balance, APR & payment'
        : 'Nothing — use amount × growth';

    // Growth is hidden for a liability (a balance plus payoff terms, not a rate)
    // and for *any* linked row: a link owns its series, so growth_pct has always
    // been ignored there. Hiding it says so, rather than leaving a field that
    // takes a number and quietly discards it.
    const linkedNow = itemLink.value !== '';
    document.getElementById('itemGrowthField').classList.toggle('d-none', isLiability || linkedNow);
    // A liability's growth is forced to 0; switching back to a growing kind
    // before saving restores the default the field opened on, not the forced 0.
    const growth = document.getElementById('itemGrowth');
    if (isLiability) {
        if (growth.value !== '0') growth.dataset.forced = '1';
        growth.value = '0';
    } else if (growth.dataset.forced === '1') {
        growth.value = growth.dataset.default;
        delete growth.dataset.forced;
    }
    document.getElementById('itemAmortFields').classList.toggle('d-none', !isLiability || linkedNow);

    // A linked row takes its value from the linked record, so the amount here is
    // not an input — it is a readout. Readonly rather than disabled because the
    // field must still post: base_amount is required, and it is what the row
    // falls back to if the link ever breaks.
    const base = document.getElementById('itemBase');
    const linked = itemLink.value !== '';
    base.readOnly = linked;
    // Same locked look as the planner's itemized amounts.
    base.classList.toggle('derived', linked);
    document.getElementById('itemBaseHint').classList.toggle('d-none', !linked);
    if (linked) {
        // The saved link's current first-year value; a link *just chosen* has no
        // resolved value until it is saved. It must never blank the field: the
        // amount is required and readonly here, so an empty one is a 422 the
        // user cannot clear by hand — which is what stopped every linked row
        // from being created at all. Fall back to whatever figure is already
        // there, and to 0 for a new row, which is exactly what base_amount is
        // for: the value the row falls back to if the link ever breaks.
        const known = itemLink.value === base.dataset.linkedFor ? base.dataset.linkedValue : '';
        base.value = known || base.value || '0';
        base.placeholder = 'Taken from the linked record';
    } else {
        base.placeholder = '';
    }
}

itemKind?.addEventListener('change', syncItemFields);
itemLink?.addEventListener('change', syncItemFields);

document.getElementById('itemModal')?.addEventListener('show.bs.modal', (e) => {
    const t = e.relatedTarget;
    const isEdit = t.dataset.mode === 'edit';
    document.getElementById('itemModalTitle').textContent = isEdit ? 'Edit Line Item' : 'Add Line Item';
    document.getElementById('itemMethod').value = isEdit ? 'PUT' : 'POST';
    document.getElementById('itemForm').action = isEdit ? `/insurance-line-items/${t.dataset.id}` : itemStoreUrl;
    document.getElementById('itemName').value = isEdit ? t.dataset.name : '';
    itemKind.value = isEdit ? t.dataset.kind : '{{ $defaultItemKind->value }}';
    const base = document.getElementById('itemBase');
    base.value = isEdit ? t.dataset.base : '0';
    base.dataset.linkedValue = isEdit ? (t.dataset.linkedValue || '') : '';
    base.dataset.linkedFor = isEdit ? (t.dataset.link || '') : '';
    const growthField = document.getElementById('itemGrowth');
    growthField.value = isEdit ? t.dataset.growth : growthField.dataset.default;
    delete growthField.dataset.forced;
    document.getElementById('itemApr').value = isEdit ? t.dataset.apr : '';
    document.getElementById('itemMonthly').value = isEdit ? t.dataset.monthly : '';
    document.getElementById('itemWithdrawal').value = isEdit ? t.dataset.withdrawal : '';
    document.getElementById('itemStartYear').value = isEdit ? t.dataset.startYear : '';
    document.getElementById('itemEndYear').value = isEdit ? t.dataset.endYear : '';
    itemLink.value = isEdit ? t.dataset.link : '';
    document.getElementById('itemNote').value = isEdit ? t.dataset.note : '';
    const del = document.getElementById('itemDelete');
    del.classList.toggle('d-none', !isEdit);
    del.dataset.id = isEdit ? t.dataset.id : '';
    syncItemFields();
});

// The link <select> packs type and id into one value; unpack on submit. Must stay
// bound to the form itself: modal-form.js reads FormData from a listener
// delegated on document, which runs after this one has filled the hidden fields.
document.getElementById('itemForm')?.addEventListener('submit', () => {
    const [type, id] = document.getElementById('itemLink').value.split(':');
    document.getElementById('itemLinkedType').value = type || '';
    document.getElementById('itemLinkedId').value = id || '';
});

document.getElementById('itemDelete')?.addEventListener('click', () => {
    if (!confirm('Remove this line item and its overrides?')) return;
    const form = document.getElementById('itemDeleteForm');
    form.action = `/insurance-line-items/${document.getElementById('itemDelete').dataset.id}`;
    form.submit();
});
</script>
@endpush
