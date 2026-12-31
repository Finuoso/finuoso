@extends('layouts.app')

@section('title', 'Finuoso: Bills & Subscriptions')

@php
    $statuses = \App\Enums\BillDateStatus::class;

    // "today", "tomorrow", "in 6 days": how far off a date still to come is.
    $away = function (\Illuminate\Support\Carbon $on) use ($today): string {
        $days = (int) round($today->diffInDays($on));

        return match (true) {
            $days === 0 => 'today',
            $days === 1 => 'tomorrow',
            $days < 60 => "in {$days} days",
            default => 'in '.(int) round($days / 30.4).' months',
        };
    };
@endphp

@section('content')
{{--
    What comes round, when it is next due and what it costs a year. A bill is an
    expectation: nothing on this page is money spent, and no total elsewhere
    counts it (the bill rule in docs/bills-rules.md), which is why the lead says
    what the page is for rather than calling these payments.
--}}
<x-page-header
    title="Bills & Subscriptions"
    lead="What comes round, when it is next due, and what it all costs in a year." />

<x-flash-errors />
<x-guidance-arrival :arrival="$arrival" />

<div class="card mb-4">
    <div class="card-header section-head">
        <span class="toolbar-shrink">Bills</span>
        <span class="d-flex align-items-center gap-2">
            <x-help-link key="bills" label="How bills work" collapse="sm" />
            <button type="button" class="btn btn-sm btn-primary" data-bs-toggle="modal" data-bs-target="#billModal"
                    data-mode="new">Add Bill</button>
        </span>
    </div>
    <div class="card-body p-0">
        @if ($active->isEmpty())
            <p class="text-muted text-center my-3 px-3">
                {{ $stopped->isEmpty()
                    ? 'No bills yet. Add your rent, your insurance or a streaming service to see what is due next and what they cost you in a year.'
                    : 'Nothing is active right now.' }}
            </p>
        @else
            <div class="table-responsive">
                <table class="table table-hover mb-0 align-middle table-stack">
                    <thead>
                        <tr>
                            <th>Bill</th>
                            <th>Next due</th>
                            <th class="text-end">Amount</th>
                            <th class="text-end">A year</th>
                            <th></th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($active as $row)
                            @php
                                $bill = $row['bill'];
                                $agenda = $row['agenda'];
                                $current = $agenda->current();
                                $answered = $agenda->answered;
                                $about = array_filter([$bill->category?->name, $accounts->find($bill->account_id)?->name]);
                            @endphp
                            <tr id="bill{{ $bill->id }}" @class(['table-warning' => $arrival?->highlights($bill->id, 'bill_ids')])>
                                <td>
                                    {{ $bill->name }}
                                    @if ($bill->onTrial($agenda))
                                        <span class="badge text-bg-info">Free trial</span>
                                    @endif
                                    <x-note-badge :note="$bill->note" edit="#editBill{{ $bill->id }}" />
                                    @if ($about)
                                        <div class="small text-muted">{{ implode(' · ', $about) }}</div>
                                    @endif
                                    @include('bills.partials._budgeted')
                                </td>
                                <td data-label="Next due">
                                    @if ($agenda->unanswered)
                                        <div>
                                            {{ $current->on->format('M j, Y') }}
                                            <span class="badge text-bg-warning">Not marked paid</span>
                                        </div>
                                        <div class="small text-muted">Then {{ $agenda->next->on->format('M j, Y') }}</div>
                                        @if ($lastSeen[$bill->id])
                                            <div class="small text-muted">No payment for this one in your ledger</div>
                                        @endif
                                    @else
                                        <div>{{ $current->on->format('M j, Y') }}</div>
                                        <div @class(['small', 'fw-semibold' => $current->on->isSameDay($today), 'text-muted' => ! $current->on->isSameDay($today)])>Due {{ $away($current->on) }}@if ($current->moved()), moved from {{ $current->scheduled->format('M j') }}@endif</div>
                                    @endif
                                    @if ($answered)
                                        <form class="small text-muted" method="post"
                                              action="{{ route('bills.dates.destroy', [$bill, $answered->due_on->toDateString()]) }}">
                                            @csrf @method('DELETE')
                                            {{ $answered->status === $statuses::Paid
                                                ? 'Paid '.\Illuminate\Support\Number::currency((float) $answered->amount).' on '.$answered->paid_on->format('M j, Y')
                                                : 'Skipped '.$answered->due_on->format('M j, Y') }}
                                            @include('bills.partials._matched')
                                            <button type="submit" class="btn btn-link btn-sm p-0 align-baseline"
                                                    aria-label="Undo the last answer for {{ $bill->name }}">Undo</button>
                                        </form>
                                    @endif
                                </td>
                                <td class="text-end stack-half" data-label="Amount">
                                    <div>@if ($bill->amount_varies)<span class="text-muted">about</span> @endif<x-money :amount="$current->amount" /></div>
                                    <div class="small text-muted">{{ $bill->frequency->label() }}</div>
                                    @if ($prices[$bill->id] !== null)
                                        <form class="small" method="post" action="{{ route('bills.price', $bill) }}">
                                            @csrf @method('PUT')
                                            <input type="hidden" name="amount" value="{{ \App\Support\Money::plain($prices[$bill->id]) }}">
                                            Last paid <x-money :amount="$prices[$bill->id]" />
                                            <button type="submit" class="btn btn-link btn-sm p-0 align-baseline"
                                                    aria-label="Use the last price paid for {{ $bill->name }}">Use it</button>
                                        </form>
                                    @endif
                                </td>
                                <td class="text-end stack-half" data-label="A year"><x-money :amount="$bill->annual()" /></td>
                                <td class="text-end stack-actions">
                                    <button type="button" class="btn btn-sm btn-outline-success"
                                            data-bs-toggle="modal" data-bs-target="#billDateModal"
                                            data-action="{{ route('bills.dates.update', [$bill, $current->scheduled->toDateString()]) }}"
                                            data-name="{{ $bill->name }}"
                                            data-due-label="{{ $current->on->format('F j, Y') }}"
                                            data-due="{{ $current->on->toDateString() }}"
                                            data-amount="{{ \App\Support\Money::plain($current->amount) }}">Mark paid</button>
                                    @if (in_array($bill->account_id, $handKept, true))
                                        <a class="btn btn-sm btn-outline-secondary" href="{{ route('ledger.index', [$bill->account_id, 'bill' => $bill->id]) }}"
                                           aria-label="Record payment for {{ $bill->name }}">Record payment</a>
                                    @endif
                                    <button type="button" class="btn btn-sm btn-outline-primary" id="editBill{{ $bill->id }}"
                                            @include('bills.partials._edit-data')>Edit</button>
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                    <tfoot>
                        <tr>
                            <td colspan="3"><span class="fw-bold">Total</span>
                                <span class="small text-muted">about {{ \Illuminate\Support\Number::currency(round($annual / 12, 2)) }} a month</span></td>
                            <td class="text-end fw-bold"><x-money :amount="$annual" /></td>
                            <td></td>
                        </tr>
                    </tfoot>
                </table>
            </div>
        @endif
    </div>
</div>

@if ($paychecks->isNotEmpty())
    @include('bills.partials._paychecks')
@endif

@if ($suggestions !== [])
    @include('bills.partials._suggestions')
@endif

@if ($stopped->isNotEmpty())
    <div class="card mb-4">
        <div class="card-header">Paused and ended</div>
        <ul class="list-group list-group-flush">
            @foreach ($stopped as $row)
                @php
                    $bill = $row['bill'];
                    $since = $bill->isPaused()
                        ? 'paused '.\App\Support\UserClock::local($bill->paused_at)->format('M j, Y')
                        : ($bill->ends_on->lessThan($today) ? 'ended ' : 'ends ').$bill->ends_on->format('M j, Y');
                @endphp
                <li class="list-group-item d-flex justify-content-between align-items-center flex-wrap gap-2">
                    <span>
                        {{ $bill->name }}
                        <x-note-badge :note="$bill->note" edit="#editBill{{ $bill->id }}" />
                        <span class="small text-muted">{{ $since }} · <x-money :amount="$bill->amount" /> {{ $bill->frequency->label() }}</span>
                    </span>
                    <span class="d-flex flex-wrap gap-2">
                        <form method="post" action="{{ route('bills.state', $bill) }}">
                            @csrf @method('PUT')
                            <input type="hidden" name="state" value="active">
                            <button type="submit" class="btn btn-sm btn-outline-secondary">Start again</button>
                        </form>
                        <button type="button" class="btn btn-sm btn-outline-primary" id="editBill{{ $bill->id }}"
                                @include('bills.partials._edit-data') data-stopped="1">Edit</button>
                        <form method="post" action="{{ route('bills.destroy', $bill) }}"
                              data-confirm="Delete this {{ $bill->isPaycheck() ? 'paycheck? What you marked received' : 'bill? What you marked paid' }} goes with it.">
                            @csrf @method('DELETE')
                            <button type="submit" class="btn btn-sm btn-outline-danger">Delete</button>
                        </form>
                    </span>
                </li>
            @endforeach
        </ul>
    </div>
@endif

{{-- Add or edit a bill. --}}
<div class="modal fade" id="billModal" tabindex="-1" aria-hidden="true" data-bs-backdrop="static">
    <div class="modal-dialog modal-dialog-centered modal-dialog-scrollable">
        <form class="modal-content" method="post" data-modal-form id="billForm" action="{{ route('bills.store') }}">
            @csrf
            <input type="hidden" name="_method" id="billMethod" value="POST">
            <div class="modal-header">
                <h5 class="modal-title" id="billModalTitle">Add Bill</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body">
                <div class="mb-3">
                    <label class="form-label fw-bold" for="billName">Name</label>
                    <input type="text" class="form-control" id="billName" name="name" maxlength="60" required>
                </div>
                <div class="row">
                    <div class="col-sm-6 mb-3" data-bill-only>
                        <label class="form-label fw-bold" for="billAmount">Amount</label>
                        <div class="input-group"><span class="input-group-text">$</span>
                            <input type="text" inputmode="decimal" class="form-control money-input" id="billAmount" name="amount" required></div>
                    </div>
                    <div class="col-sm-6 mb-3">
                        <label class="form-label fw-bold" for="billFrequency">How often</label>
                        <select class="form-select" id="billFrequency" name="frequency" required>
                            @foreach (\App\Enums\BillFrequency::cases() as $frequency)
                                <option value="{{ $frequency->value }}" @if ($frequency->isSeldom()) data-seldom="1" @endif>{{ ucfirst($frequency->label()) }}</option>
                            @endforeach
                        </select>
                    </div>
                </div>
                {{-- A paycheck's amount and categories are its lines, saved from a
                     deposit, so the dialog leaves these out for one (bills.js). --}}
                <div class="form-check mb-3" data-bill-only>
                    <input class="form-check-input" type="checkbox" id="billVaries" name="amount_varies" value="1">
                    <label class="form-check-label" for="billVaries">The amount changes from one bill to the next</label>
                    <div class="form-text">For a utility or a card. Enter what it usually comes to.</div>
                </div>
                <div class="row">
                    <div class="col-sm-6 mb-3">
                        <label class="form-label fw-bold" for="billNextDue">Next due</label>
                        <input type="date" class="form-control" id="billNextDue" name="next_due_on" required>
                    </div>
                    <div class="col-sm-6 mb-3">
                        <label class="form-label fw-bold" for="billEnds">Ends <span class="fw-normal text-muted">(optional)</span></label>
                        <input type="date" class="form-control" id="billEnds" name="ends_on">
                    </div>
                </div>
                <div class="mb-3 d-none" id="billSecondDayField">
                    <label class="form-label fw-bold" for="billSecondDay">And on the</label>
                    <select class="form-select" id="billSecondDay" name="second_day" required disabled>
                        @include('bills.partials._second-day-options')
                    </select>
                    <div class="form-text">The other day of the month. If the next one falls on the last day of its month, it stays on the last day of every month.</div>
                </div>
                <div class="form-check mb-3" data-bill-only>
                    <input class="form-check-input" type="checkbox" id="billTrial" name="trial" value="1">
                    <label class="form-check-label" for="billTrial">It is a free trial until then</label>
                </div>
                {{-- Shown for a trial, and for what comes less often than monthly:
                     the bill-reminder rule in docs/bills-rules.md. --}}
                <div class="mb-3" id="billRemindField">
                    <label class="form-label fw-bold" for="billRemind">Remind me</label>
                    <select class="form-select" id="billRemind" name="remind_days">
                        <option value="">No reminder</option>
                        @foreach (\App\Http\Controllers\BillController::REMIND as $days => $label)
                            <option value="{{ $days }}">{{ $label }}</option>
                        @endforeach
                    </select>
                    <div class="form-text">It shows in your suggestions when you open Finuoso.</div>
                </div>
                @if ($categories->isNotEmpty())
                    <div class="mb-3" data-bill-only>
                        <label class="form-label fw-bold" for="billCategory">Category</label>
                        <select class="form-select" id="billCategory" name="category_id" data-category-picker required>
                            <x-category-options :categories="$categories" placeholder="Choose a category" />
                        </select>
                    </div>
                @endif
                @if ($accounts->isNotEmpty())
                    <div class="mb-3" data-bill-only>
                        <label class="form-label fw-bold" for="billAccount">Paid from <span class="fw-normal text-muted">(optional)</span></label>
                        <select class="form-select" id="billAccount" name="account_id">
                            <option value="">— none —</option>
                            @foreach ($accounts as $account)
                                <option value="{{ $account->id }}">{{ $account->name }}</option>
                            @endforeach
                        </select>
                    </div>
                @endif
                <div class="mb-0">
                    <label class="form-label fw-bold" for="billNote">Note <span class="fw-normal text-muted">(optional)</span></label>
                    <textarea class="form-control" id="billNote" name="note" rows="2" maxlength="2000"></textarea>
                </div>
                {{-- What matching goes by (the matching rule in docs/bills-rules.md). --}}
                @if (\App\Support\CurrentUser::accountsEnabled())
                    <div class="mt-3">
                        <label class="form-label fw-bold" for="billMerchant">Payee in your ledger <span class="fw-normal text-muted">(optional)</span></label>
                        <input type="text" class="form-control" id="billMerchant" name="merchant" maxlength="191" autocomplete="off">
                        <div class="form-text">Only if it differs from the name. A payment from this payee marks the date for you.</div>
                    </div>
                @endif
                <p class="form-text mb-0 mt-3 d-none" data-paycheck-only>To change the amounts, break down a newer deposit in your ledger and save it to this paycheck.</p>
                {{-- Buttons for the two small forms below the modal: a form cannot
                     nest, and these act at once rather than waiting for Save. --}}
                <div class="border-top mt-3 pt-3 d-none" id="billStop">
                    <div class="form-text mt-0 mb-2">Pausing or ending keeps the record and what you marked. Deleting removes both.</div>
                    <div class="d-flex flex-wrap gap-2">
                        <button type="submit" class="btn btn-sm btn-outline-secondary" form="billStateForm" name="state" value="paused">Pause</button>
                        <button type="submit" class="btn btn-sm btn-outline-secondary" form="billStateForm" name="state" value="ended">End</button>
                        <button type="submit" class="btn btn-sm btn-outline-danger" form="billDeleteForm">Delete</button>
                    </div>
                </div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
                <button type="submit" class="btn btn-primary">Save</button>
            </div>
        </form>
    </div>
</div>
<form method="post" id="billStateForm">@csrf @method('PUT')</form>
<form method="post" id="billDeleteForm" data-confirm="Delete this? What you marked goes with it.">@csrf @method('DELETE')</form>

{{-- What became of one due date. Opens on "paid", the answer nearly every time. --}}
<div class="modal fade" id="billDateModal" tabindex="-1" aria-hidden="true" data-bs-backdrop="static">
    <div class="modal-dialog modal-dialog-centered">
        <form class="modal-content" method="post" data-modal-form id="billDateForm">
            @csrf @method('PUT')
            <div class="modal-header">
                <h5 class="modal-title" id="billDateTitle"></h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body">
                <p class="text-muted" id="billDateDue"></p>
                <fieldset class="mb-3">
                    <legend class="visually-hidden">What happened with this one</legend>
                    @foreach ([
                        [$statuses::Paid, 'I paid it'],
                        [$statuses::Skipped, 'Skip it this time'],
                        [$statuses::Changed, 'The date or the amount is different this time'],
                    ] as [$status, $label])
                        <div class="form-check">
                            <input class="form-check-input" type="radio" name="status" id="billDate{{ ucfirst($status->value) }}"
                                   value="{{ $status->value }}" @checked($loop->first)>
                            <label class="form-check-label" for="billDate{{ ucfirst($status->value) }}" @if ($status === $statuses::Paid) data-out="I paid it" data-in="It arrived" @endif>{{ $label }}</label>
                        </div>
                    @endforeach
                </fieldset>
                {{-- Each field is shown for the answers it names, and disabled for
                     the rest: a hidden required control would block the form. --}}
                <div class="row">
                    <div class="col-sm-6 mb-3" data-bill-answers="paid changed">
                        <label class="form-label fw-bold" for="billDateAmount">Amount</label>
                        <div class="input-group"><span class="input-group-text">$</span>
                            <input type="text" inputmode="decimal" class="form-control money-input" id="billDateAmount" name="amount" required></div>
                    </div>
                    <div class="col-sm-6 mb-3" data-bill-answers="paid">
                        <label class="form-label fw-bold" for="billDatePaidOn" data-out="Paid on" data-in="Arrived on">Paid on</label>
                        <input type="date" class="form-control" id="billDatePaidOn" name="paid_on" required
                               max="{{ $today->toDateString() }}" data-today="{{ $today->toDateString() }}">
                    </div>
                    <div class="col-sm-6 mb-3" data-bill-answers="changed">
                        <label class="form-label fw-bold" for="billDateMovedTo">Due on</label>
                        <input type="date" class="form-control" id="billDateMovedTo" name="moved_to" required>
                    </div>
                </div>
                <p class="form-text mb-0">This is for your own record. It adds nothing to your accounts or your worksheet.</p>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
                <button type="submit" class="btn btn-primary">Save</button>
            </div>
        </form>
    </div>
</div>
@endsection
