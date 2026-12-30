@extends('layouts.app')

@section('title', 'Finuoso: Giving Causes')

@section('main-class', 'container-fluid container-cards')

@section('content')
@php($year = $giving->year)
@php($plan = $giving->plan)
@php($summary = $giving->summary)
@php($hasLines = $giving->lines->hasChoice())
@include('giving.partials._header')

<x-flash-errors />

@include('giving.partials._summary')

{{-- One cause has no order to put it in. --}}
@php($reorderable = $giving->causes->count() > 1)

{{-- One row per cause. A cause is kept from year to year; what it gets is this
     year's alone. The value cell autosaves (money-cell.js) and an emptied cell
     removes the cause from this year without deleting it. A percentage is a
     share of the plan, so it carries no cadence. --}}
<div class="card" id="givingGrid">
    <div class="card-header d-flex flex-wrap justify-content-between align-items-center gap-2">
        <span>
            Causes in {{ $year }}
            <x-sort-restore for="givingCausesTable" manual class="ms-2" />
        </span>
        <button type="button" class="btn btn-sm btn-primary" data-bs-toggle="modal" data-bs-target="#givingCauseModal"
                data-mode="new">Add Cause</button>
    </div>
    @if ($giving->causes->isEmpty())
        <div class="card-body text-center text-muted">
            No causes yet. Add the people, places and organizations you give to.
        </div>
    @else
        @if ($hasLines)
            {{-- What each line's causes come to against its share, repainted by giving.js on every save. --}}
            <div class="card-body py-2 border-bottom small d-flex flex-wrap gap-3">
                @foreach ($giving->lines->lines as $line)
                    <span @class(['text-warning-emphasis' => $line->over() > 0]) data-giving-line-used="{{ $line->setting->category_id }}">{{ $line->category()->name }}:
                        <span class="fw-semibold" data-giving-line-figures><x-money :amount="$line->used" :precision="0" /> of <x-money :amount="$line->planned" :precision="0" /></span></span>
                @endforeach
                @if ($giving->lines->offLine > 0 || $giving->lines->offLineUsed > 0)
                    <span data-giving-line-used="{{ \App\Giving\GivingYear::OFF_LINE }}">Not on a line:
                        <span class="fw-semibold" data-giving-line-figures><x-money :amount="$giving->lines->offLineUsed" :precision="0" /> of <x-money :amount="$giving->lines->offLine" :precision="0" /></span></span>
                @endif
            </div>
        @endif
        <div class="table-responsive">
            <table class="table mb-0 align-middle giving-grid" id="givingCausesTable" data-sortable>
                <thead>
                    <tr>
                        @if ($reorderable)
                            <th class="position-relative"><span class="visually-hidden">Order</span></th>
                        @endif
                        <x-sort-th>Cause</x-sort-th>
                        <th class="giving-value-col">Amount</th>
                        <th>How</th>
                        <th>How often</th>
                        @if ($hasLines)<th>Comes out of</th>@endif
                        <x-sort-th type="number" class="text-end">Over the year</x-sort-th>
                        <x-sort-th type="number" class="text-end">Share</x-sort-th>
                        {{-- position-relative: a visually-hidden label is absolutely positioned, and with
                             no positioned ancestor it escapes the scrolling table and widens the page. --}}
                        <th class="text-end position-relative"><span class="visually-hidden">Actions</span></th>
                    </tr>
                </thead>
                <tbody @if ($reorderable) data-reorder-url="{{ route('giving.causes.order', $year) }}" @endif>
                    @foreach ($giving->causes as $cause)
                        @php($allocation = $giving->allocationFor($cause))
                        @php($row = $summary->row($cause->id))
                        @php($mode = $allocation?->mode ?? \App\Enums\GivingAllocationMode::Amount)
                        @php($url = route('giving.allocations.update', [$year, $cause]))
                        <tr data-giving-row="{{ $cause->id }}" data-url="{{ $url }}" @if ($reorderable) data-reorder-id="{{ $cause->id }}" @endif>
                            @if ($reorderable)
                                <td class="drag-cell"><x-drag-handle :label="$cause->name" /></td>
                            @endif
                            <td data-sort-value="{{ $cause->name }}">
                                {{ $cause->name }}
                                <span class="text-muted small d-block">{{ $cause->kind->label() }}@if ($cause->isArchived()) &middot; archived @endif</span>
                                <x-note-badge :note="$cause->note" edit="#editGivingCause{{ $cause->id }}" :label="'note for '.$cause->name" />
                            </td>
                            <td>
                                <input type="text" inputmode="decimal" class="form-control form-control-sm text-end"
                                       value="{{ $allocation ? number_format((float) $allocation->value, 2, '.', ',') : '' }}"
                                       placeholder="0.00" aria-label="{{ $cause->name }} amount" data-giving-value>
                            </td>
                            <td>
                                <select class="form-select form-select-sm" aria-label="{{ $cause->name }}: dollars or a share of the plan" data-giving-mode>
                                    @foreach (\App\Enums\GivingAllocationMode::cases() as $option)
                                        <option value="{{ $option->value }}" @selected($mode === $option)>{{ $option === \App\Enums\GivingAllocationMode::Amount ? 'Dollars' : '% of plan' }}</option>
                                    @endforeach
                                </select>
                            </td>
                            <td>
                                <select class="form-select form-select-sm" aria-label="{{ $cause->name }}: how often"
                                        data-giving-cadence @disabled($mode === \App\Enums\GivingAllocationMode::Percent)>
                                    @foreach ($cadences as $option)
                                        <option value="{{ $option->value }}" @selected(($allocation?->cadence ?? \App\Enums\GivingCadence::Annual) === $option)>{{ $option->label() }}</option>
                                    @endforeach
                                </select>
                            </td>
                            @if ($hasLines)
                                @php($choice = $giving->lineChoice($cause))
                                <td>
                                    <select class="form-select form-select-sm giving-line-col" aria-label="{{ $cause->name }}: budget line" data-giving-line
                                            data-default="{{ $giving->lines->only()?->setting->category_id ?? \App\Giving\GivingYear::OFF_LINE }}">
                                        @foreach ($giving->lines->lines as $line)
                                            <option value="{{ $line->setting->category_id }}" @selected($choice === (string) $line->setting->category_id)>{{ $line->category()->name }}</option>
                                        @endforeach
                                        <option value="{{ \App\Giving\GivingYear::OFF_LINE }}" @selected($choice === \App\Giving\GivingYear::OFF_LINE)>Not on a line</option>
                                    </select>
                                </td>
                            @endif
                            <td class="text-end" data-giving-annual data-sort-value="{{ $row['annual'] ?? '' }}">@if ($row)<x-money :amount="$row['annual']" :precision="0" />@else<span class="text-muted">&mdash;</span>@endif</td>
                            <td class="text-end" data-giving-share data-sort-value="{{ $row['share'] ?? '' }}">@if ($row && $row['share'] !== null){{ $row['share'] }}%@else<span class="text-muted">&mdash;</span>@endif</td>
                            <td class="text-end text-nowrap">
                                <button type="button" class="btn btn-sm btn-outline-primary" id="editGivingCause{{ $cause->id }}"
                                        data-bs-toggle="modal" data-bs-target="#givingCauseModal" data-mode="edit"
                                        data-cause="{{ json_encode(['id' => $cause->id, 'name' => $cause->name, 'kind' => $cause->kind->value, 'note' => $cause->note]) }}">Edit</button>
                                <form class="d-inline" method="post" action="{{ route('giving.causes.update', $cause) }}">
                                    @csrf @method('PUT')
                                    <input type="hidden" name="archived" value="{{ $cause->isArchived() ? 0 : 1 }}">
                                    <button type="submit" class="btn btn-sm btn-outline-secondary"
                                            title="{{ $cause->isArchived() ? 'List it again in every year' : 'Stop listing it in years it has nothing in' }}">{{ $cause->isArchived() ? 'Restore' : 'Archive' }}</button>
                                </form>
                                <form class="d-inline" method="post" action="{{ route('giving.causes.destroy', $cause) }}"
                                      data-confirm="Delete {{ $cause->name }}? Its amounts in every year go with it. Archive it instead to keep them.">
                                    @csrf @method('DELETE')
                                    <button type="submit" class="btn btn-sm btn-outline-danger">Delete</button>
                                </form>
                            </td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
        <div class="card-footer small text-muted">
            A percentage is a share of your plan, so it moves when the plan does; a dollar amount stays put.
            @unless ($plan) Set a plan on the How much tab and percentages will have something to be a share of. @endunless
        </div>
    @endif
</div>

@include('giving.partials._cause-modal')
@endsection
