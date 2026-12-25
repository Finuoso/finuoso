@extends('layouts.app')

@section('title', 'Finuoso: Investment Performance')
@section('main-class', 'container-fluid container-cards')

@section('content')
@include('investment-performance.partials._header')

<x-flash-errors />

<div class="card mb-4">
    <div class="card-header">Your accounts</div>
    @if ($all->isEmpty())
        <div class="card-body text-muted">No accounts yet. Add your first one below.</div>
    @else
        <div class="table-responsive">
            <table class="table mb-0 align-middle table-stack-lg">
                <thead>
                    {{-- A field takes no width of its own, so its heading sets the column's. Stacked, the headings go and so do the widths. --}}
                    <tr>
                        <th style="min-width: 13rem;">Name</th>
                        <th style="min-width: 11rem;">Strategy</th>
                        <th>Benchmark</th>
                        <th class="text-end">Months recorded</th>
                        <th class="text-end">Actions</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach ($all as $item)
                        @php($formId = 'performanceAccount'.$item->id)
                        <tr @class(['text-muted' => $item->isArchived()])>
                            <td data-label="Name">
                                <input type="text" class="form-control form-control-sm" name="name" form="{{ $formId }}"
                                       value="{{ $item->name }}" maxlength="80" required aria-label="Name of {{ $item->name }}">
                            </td>
                            <td data-label="Strategy">
                                <input type="text" class="form-control form-control-sm" name="strategy" form="{{ $formId }}"
                                       value="{{ $item->strategy }}" maxlength="80" placeholder="Optional" aria-label="Strategy for {{ $item->name }}">
                            </td>
                            <td class="stack-half" data-label="Benchmark">
                                <input type="hidden" name="is_benchmark" value="0" form="{{ $formId }}">
                                <input type="checkbox" class="form-check-input" name="is_benchmark" value="1" form="{{ $formId }}"
                                       @checked($item->is_benchmark) aria-label="{{ $item->name }} is a benchmark">
                            </td>
                            <td class="text-end stack-half" data-label="Months recorded">{{ $item->months_count }}</td>
                            <td class="text-end text-nowrap stack-actions">
                                <form method="post" id="{{ $formId }}" class="d-inline"
                                      action="{{ route('investment-performance.accounts.update', $item) }}">
                                    @csrf @method('PUT')
                                    <button type="submit" class="btn btn-sm btn-outline-primary">Save</button>
                                </form>
                                <form method="post" class="d-inline" action="{{ route('investment-performance.accounts.update', $item) }}">
                                    @csrf @method('PUT')
                                    <input type="hidden" name="archived" value="{{ $item->isArchived() ? 0 : 1 }}">
                                    <button type="submit" class="btn btn-sm btn-outline-secondary">{{ $item->isArchived() ? 'Restore' : 'Archive' }}</button>
                                </form>
                                <form method="post" class="d-inline" action="{{ route('investment-performance.accounts.destroy', $item) }}"
                                      data-confirm="Delete {{ $item->name }} and all {{ $item->months_count }} of its recorded months? Archive it instead to keep its history.">
                                    @csrf @method('DELETE')
                                    <button type="submit" class="btn btn-sm btn-outline-danger">Delete</button>
                                </form>
                            </td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    @endif
</div>

<div class="card">
    <div class="card-header">Add an account</div>
    <div class="card-body">
        <form method="post" action="{{ route('investment-performance.accounts.store') }}" class="row g-3 align-items-end">
            @csrf
            <div class="col-md-4">
                <label class="form-label fw-bold" for="performanceAccountName">Name</label>
                <input type="text" class="form-control" id="performanceAccountName" name="name" maxlength="80"
                       placeholder="e.g. Brokerage A" value="{{ old('name') }}" required>
            </div>
            <div class="col-md-4">
                <label class="form-label fw-bold" for="performanceAccountStrategy">Strategy</label>
                <input type="text" class="form-control" id="performanceAccountStrategy" name="strategy" maxlength="80"
                       placeholder="Optional, e.g. Index funds" value="{{ old('strategy') }}">
            </div>
            <div class="col-md-2">
                <div class="form-check">
                    <input type="checkbox" class="form-check-input" id="performanceAccountBenchmark" name="is_benchmark" value="1" @checked(old('is_benchmark'))>
                    <label class="form-check-label" for="performanceAccountBenchmark">Benchmark</label>
                </div>
            </div>
            <div class="col-md-2 text-end">
                <button type="submit" class="btn btn-primary">Add</button>
            </div>
            <div class="col-12 form-text mt-1">A benchmark is something to compare your accounts with, such as a model portfolio you track the value of. It is never added into your totals.</div>
        </form>
    </div>
</div>
@endsection
