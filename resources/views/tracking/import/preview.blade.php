@extends('layouts.app')

@section('title', 'Finuoso: Import Tracking Worksheet')

{{-- Mirrors the worksheet's twelve-month layout, so it wants the worksheet's width. --}}
@section('main-class', 'container-fluid container-grid')

@section('content')
<div class="d-flex justify-content-between align-items-center mt-3 mb-3">
    <h1 class="h3 mb-0">Import Tracking</h1>
    <span class="badge text-bg-primary fs-6">Importing into {{ $year }}</span>
</div>

@if ($headerError)
    <div class="alert alert-danger">{{ $headerError }}</div>
@endif

@php($unmatched = collect($rows)->where('error', 'No category named this')->values())
{{-- Names this import's own mappings resolved, read off the sources so a name
     summed into a merged row is found too. Re-offered below, collapsed, so a
     choice can be changed without Start Over — a mapping outranks every other
     tier in parseRows(), so re-posting the picker is the whole of a change. --}}
@php($mapped = collect($rows)->flatMap(fn ($r) => $r['sources'])
    ->where('resolved_by', 'mapping')
    ->filter(fn ($s) => isset($mappings[$s['match_key']]))
    ->unique('match_key')->values())
@php($remembered = collect($rows)->where('resolved_by', 'alias'))
@php($byId = $categories->keyBy('id'))
@php($summed = collect($rows)->filter(fn ($r) => count($r['sources']) > 1))
@php($repeats = $summed->where('duplicate_names', true))

@if (empty($rows))
    <div class="alert alert-info">
        Nothing to import: every row in the file has all twelve months blank.
    </div>
@endif

{{-- See the ledger preview's copy of this for why the config is an attribute
     rather than an argument. This page renders no rule modal, so it carries none
     of the three keys the rule half reads. --}}
<div x-data="importCategories"
     data-config="{{ json_encode([
        'storeUrl' => route('categories.store'),
        'headings' => collect(App\Enums\CashFlow::cases())->mapWithKeys(fn ($c) => [$c->value => $c->sectionHeading()]),
        'separator' => config('finuoso.category_option_separator'),
        'sort' => App\Support\CurrentUser::categorySort()->value,
     ]) }}">

<form method="post" action="{{ route('tracking.import.commit', $year) }}">
    @csrf
    <input type="hidden" name="token" value="{{ $token }}">
    {{-- The flips the grid below was rendered with, so committing writes what is
         on screen. Each banner section's button overrides its own by posting
         set_flip / set_flip_income, which the controller reads first — see
         requestedFlip() and requestedIncomeFlip(). --}}
    <input type="hidden" name="flip_signs" value="{{ $flipSigns ? 1 : 0 }}">
    <input type="hidden" name="flip_income" value="{{ $flipIncome ? 1 : 0 }}">

    @include('tracking.import._sign-banner')

    {{-- Mappings already applied stay in the form so they survive the next
         round trip; the pickers below re-post the ones still on screen, which
         includes every name a mapping resolved. --}}
    @foreach ($mappings as $key => $mapping)
        @unless ($unmatched->contains('match_key', $key) || $mapped->contains('match_key', $key))
            <input type="hidden" name="mappings[{{ $key }}]" value="{{ $mapping['category_id'] }}">
            @unless ($mapping['remember'])
                <input type="hidden" name="once[{{ $key }}]" value="1">
            @endunless
        @endunless
    @endforeach

    @if ($unmatched->isNotEmpty() || $mapped->isNotEmpty())
        <div @class(['card mb-4', 'border-warning' => $unmatched->isNotEmpty()])>
            <div class="card-header">
                @if ($unmatched->isNotEmpty())
                    Names that need a category
                    <span class="text-muted small ms-2">
                        Pick one for each, then <strong>Apply mappings</strong>. Unmapped names are skipped.
                    </span>
                @else
                    Your mappings
                    <span class="text-muted small ms-2">
                        Every name in the file has a category.
                    </span>
                @endif
            </div>
            <div class="card-body">
                @if ($unmatched->isNotEmpty())
                <div class="row row-cols-1 row-cols-lg-2 g-3">
                    @foreach ($unmatched as $row)
                        <div class="col">
                            <label class="form-label fw-bold mb-1 d-block text-truncate"
                                   for="map-{{ $row['match_key'] }}">
                                {{ $row['category_name'] }}
                                @if ($row['suggested_id'])
                                    <span class="badge text-bg-warning ms-1">Suggested</span>
                                @else
                                    <span class="badge text-bg-secondary ms-1">No match</span>
                                @endif
                            </label>
                            <div class="d-flex gap-2 align-items-center">
                                <select data-category-picker class="form-select form-select-sm" id="map-{{ $row['match_key'] }}"
                                        name="mappings[{{ $row['match_key'] }}]"
                                        data-cat-key="{{ $row['match_key'] }}"
                                        aria-label="Category for {{ $row['category_name'] }}">
                                    <x-category-options :categories="$categories"
                                                       :selected="$row['suggested_id']"
                                                       placeholder="— choose a category —" />
                                </select>
                                <button type="button" class="btn btn-sm btn-outline-primary text-nowrap"
                                        data-bs-toggle="modal" data-bs-target="#newCategoryModal"
                                        data-cat-key="{{ $row['match_key'] }}"
                                        data-cat-name="{{ $row['category_name'] }}">New&hellip;</button>
                            </div>
                            <div class="form-check form-check-inline mt-1">
                                <input class="form-check-input" type="checkbox" value="1"
                                       id="once-{{ $row['match_key'] }}" name="once[{{ $row['match_key'] }}]">
                                <label class="form-check-label small text-muted" for="once-{{ $row['match_key'] }}">
                                    just this once &mdash; don't remember it
                                </label>
                            </div>
                        </div>
                    @endforeach
                </div>
                @endif

                {{-- Settled names, offered for changing rather than re-asked:
                     closed by default, a picker per name already showing its
                     choice. A details element rather than a collapse, so it
                     needs no script, and its fields post whether it is open or
                     not — which is what lets these replace the hidden copies. --}}
                @if ($mapped->isNotEmpty())
                    <details @class(['mt-3' => $unmatched->isNotEmpty()]) data-mapped-names>
                        <summary class="small">
                            Change a mapping you made on this import ({{ $mapped->count() }})
                        </summary>
                        <div class="row row-cols-1 row-cols-lg-2 g-3 mt-1">
                            @foreach ($mapped as $source)
                                @php($key = $source['match_key'])
                                <div class="col">
                                    <label class="form-label fw-bold mb-1 d-block text-truncate" for="map-{{ $key }}">
                                        {{ $source['name'] }}
                                    </label>
                                    <div class="d-flex gap-2 align-items-center">
                                        <select data-category-picker class="form-select form-select-sm" id="map-{{ $key }}"
                                                name="mappings[{{ $key }}]"
                                                data-cat-key="{{ $key }}"
                                                aria-label="Category for {{ $source['name'] }}">
                                            <x-category-options :categories="$categories"
                                                               :selected="$mappings[$key]['category_id']"
                                                               placeholder="— choose a category —" />
                                        </select>
                                        <button type="button" class="btn btn-sm btn-outline-primary text-nowrap"
                                                data-bs-toggle="modal" data-bs-target="#newCategoryModal"
                                                data-cat-key="{{ $key }}"
                                                data-cat-name="{{ $source['name'] }}">New&hellip;</button>
                                    </div>
                                    <div class="form-check form-check-inline mt-1">
                                        <input class="form-check-input" type="checkbox" value="1"
                                               id="once-{{ $key }}" name="once[{{ $key }}]"
                                               @checked(! $mappings[$key]['remember'])>
                                        <label class="form-check-label small text-muted" for="once-{{ $key }}">
                                            just this once &mdash; don't remember it
                                        </label>
                                    </div>
                                </div>
                            @endforeach
                        </div>
                    </details>
                @endif
            </div>
            {{-- One form, two destinations: formaction sends "Apply mappings" back to
                 the preview so the server can recompute cell states and totals with
                 the new choices, while the form's own action commits. No JS needed. --}}
            <div class="card-footer text-end">
                <button type="submit" class="btn btn-primary"
                        formaction="{{ route('tracking.import.preview', $year) }}">Apply mappings</button>
            </div>
        </div>
    @endif

    @if ($remembered->isNotEmpty())
        <div class="alert alert-secondary py-2 small">
            {{ $remembered->count() }} {{ Str::plural('name', $remembered->count()) }} resolved from
            previously remembered mappings:
            <strong>{{ $remembered->pluck('category_name')->join(', ') }}</strong>.
            <a href="{{ route('settings.import-mappings') }}" class="alert-link text-nowrap">Manage remembered names</a>
        </div>
    @endif

    {{-- Adding rows together is the feature, but it is also the one thing here
         that changes a figure without being asked to, so it says so up front
         and names the rows it used. --}}
    @if ($summed->isNotEmpty())
        <div @class(['alert py-2 small', $repeats->isNotEmpty() ? 'alert-warning' : 'alert-secondary'])>
            {{ $summed->count() }} {{ Str::plural('category', $summed->count()) }}
            {{ $summed->count() === 1 ? 'is receiving' : 'are receiving' }} more than one row;
            the amounts have been added together:
            @foreach ($summed as $row)
                <strong>{{ $byId[$row['category_id']]->name ?? '' }}</strong>
                &larr; {{ collect($row['sources'])->pluck('name')->join(', ') }}@unless ($loop->last),@endunless
            @endforeach
            @if ($repeats->isNotEmpty())
                <div class="mt-1">
                    <strong>{{ $repeats->count() === 1 ? 'One name appears' : 'Some names appear' }}
                    more than once in the file.</strong>
                    Check that a total row is not being counted alongside the rows it totals.
                </div>
            @endif
        </div>
    @endif

    <div class="card mb-4">
        <div class="card-header d-flex justify-content-between align-items-center flex-wrap gap-2">
            <span>Rows</span>
            <x-grid-zoom class="ms-auto" />
            <span class="small">
                <span class="badge text-bg-success">{{ $totals['new'] }} new</span>
                <span class="badge text-bg-warning">{{ $totals['changed'] }} changed</span>
                <span class="badge text-bg-secondary">{{ $totals['unchanged'] }} unchanged</span>
                @if ($totals['summed'] > 0)
                    <span @class(['badge', $repeats->isNotEmpty() ? 'text-bg-warning' : 'text-bg-secondary'])>
                        {{ $totals['summed'] }} summed
                    </span>
                @endif
                @if ($totals['kept'] > 0)
                    <span class="badge text-bg-info">{{ $totals['kept'] }} kept</span>
                @endif
                @if ($totals['errors'] > 0)
                    <span class="badge text-bg-danger">{{ $totals['errors'] }} with problems</span>
                @endif
            </span>
        </div>
        <div class="card-body p-0">
            <div class="table-responsive text-nowrap zoomable-grid sticky-head">
                <table class="table table-sm table-bordered table-hover mb-0 align-middle import-grid">
                    <thead>
                        <tr>
                            {{-- One cell, not two: the frozen column can only pin what sits
                                 at left: 0, and sticking a second cell there would slide it
                                 under the first. Merging the checkbox into the label is what
                                 avoids carrying a second fixed offset that every width rule
                                 would then have to know about. --}}
                            <th scope="col" class="sticky-col">Import &middot; Category</th>
                            @foreach (\App\Services\TrackingCsvService::MONTHS as $label)
                                <th class="text-end">{{ $label }}</th>
                            @endforeach
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($rows as $row)
                            @php($merged = count($row['sources']) > 1)

                            {{-- A merged group draws its parts first, then the row that
                                 actually writes. The parts are inputs: file figures only,
                                 no comparison against the worksheet and no checkbox, since
                                 a sum is one write and so carries one decision. --}}
                            @if ($merged)
                                @foreach ($row['sources'] as $source)
                                    <tr class="import-source-row">
                                        <td class="sticky-col">
                                            <span class="text-muted">{{ $source['name'] }}</span>
                                            @if (in_array($source['resolved_by'], ['alias', 'normalized', 'mapping'], true))
                                                <span class="text-muted small text-nowrap"
                                                      title="{{ $source['resolved_by'] === 'alias' ? 'Resolved from a remembered mapping' : ($source['resolved_by'] === 'mapping' ? 'Mapped by you on this import' : 'Matched apart from punctuation or spacing') }}">
                                                    &rarr; {{ $byId[$row['category_id']]->name ?? '' }}
                                                </span>
                                            @endif
                                        </td>
                                        @foreach ($source['months'] as $cell)
                                            <td @class([
                                                'text-end', 'font-monospace', 'small', 'text-muted',
                                                'table-danger' => $cell['state'] === 'error',
                                            ])
                                                @if ($cell['state'] === 'error') title="{{ $cell['error'] }}" @endif>
                                                @switch ($cell['state'])
                                                    @case('skip')  &mdash; @break
                                                    @case('error') ! @break
                                                    @default       {{ number_format($cell['value'], 2) }}
                                                @endswitch
                                            </td>
                                        @endforeach
                                    </tr>
                                @endforeach
                            @endif

                            @php($label = $merged
                                ? ($byId[$row['category_id']]->name ?? '')
                                : ($row['category_name'] !== '' ? $row['category_name'] : '—'))

                            <tr @class([
                                'table-danger' => $row['error'] !== null,
                                'table-secondary import-total-row' => $merged,
                            ])>
                                <td class="sticky-col">
                                    <div class="d-flex align-items-baseline gap-2">
                                        <input type="checkbox" class="form-check-input flex-shrink-0"
                                               name="rows[{{ $row['row'] }}][import]" value="1"
                                               @checked($row['error'] === null)
                                               @disabled($row['error'] !== null)
                                               aria-label="Import {{ $label }}">
                                        <span>
                                            {{ $label }}
                                            @if ($row['error'] !== null)
                                                <span class="badge text-bg-danger ms-1">{{ $row['error'] }}</span>
                                            @elseif ($merged)
                                                <span @class(['badge ms-1', $row['duplicate_names'] ? 'text-bg-warning' : 'text-bg-secondary'])
                                                      title="{{ $row['duplicate_names']
                                                          ? 'The same name appears more than once in the file'
                                                          : 'Several rows in the file map to this category' }}">
                                                    {{ $row['duplicate_names']
                                                        ? 'Same name '.count($row['sources']).'×'
                                                        : 'Summed from '.count($row['sources']).' rows' }}
                                                </span>
                                            @elseif (in_array($row['resolved_by'], ['alias', 'normalized', 'mapping'], true))
                                                {{-- The file's name differs from the category it landed on;
                                                     say which, so a resolution is never silent guesswork. --}}
                                                <span class="text-muted small text-nowrap"
                                                      title="{{ $row['resolved_by'] === 'alias' ? 'Resolved from a remembered mapping' : ($row['resolved_by'] === 'mapping' ? 'Mapped by you on this import' : 'Matched apart from punctuation or spacing') }}">
                                                    &rarr; {{ $byId[$row['category_id']]->name ?? '' }}
                                                </span>
                                            @endif
                                        </span>
                                    </div>
                                </td>
                                @foreach ($row['months'] as $month => $cell)
                                    {{-- A vacated cell: blank here, but the file fills this month
                                         in on another row, so the figure the worksheet holds is
                                         probably the same money about to be counted twice. It is
                                         the one cell on this grid the user can answer, and ticking
                                         it makes the import write a firm 0.00 over the figure
                                         rather than keeping it. The checkbox is visually hidden
                                         and its label fills the cell, so the control needs no
                                         script and costs the twelve month columns no width at
                                         all. --}}
                                    @if ($cell['state'] === 'kept' && $cell['notable'])
                                        <td class="text-end font-monospace small zero-cell">
                                            <input type="checkbox" class="visually-hidden zero-toggle"
                                                   id="zero-{{ $row['row'] }}-{{ $month }}"
                                                   name="rows[{{ $row['row'] }}][zero][]" value="{{ $month }}" @checked(isset($zeroes[$row['row']][$month]))
                                                   aria-label="Set {{ $label }} {{ \App\Services\TrackingCsvService::MONTHS[$month - 1] }} to 0.00 instead of keeping {{ $cell['current'] }}">
                                            <label for="zero-{{ $row['row'] }}-{{ $month }}"
                                                   title="Left blank in the file, but your file fills this month in on another row &mdash; click to write 0.00 here instead of keeping {{ $cell['current'] }}">
                                                {{-- Italic while it is not going to be written, upright
                                                     once it is: the provisional-figure rule, held rather
                                                     than bent. --}}
                                                <span class="zero-keep text-info fst-italic">{{ $cell['current'] }}</span>
                                                <span class="zero-set">0.00</span>
                                            </label>
                                        </td>
                                    @else
                                        <td @class([
                                            'text-end', 'font-monospace', 'small',
                                            'table-warning' => $cell['state'] === 'changed',
                                            'table-danger' => $cell['state'] === 'error',
                                            'text-muted' => in_array($cell['state'], ['skip', 'unchanged'], true),
                                            {{-- Italic for "uncontested, and still here afterwards" — the
                                                 same thing unchanged means. Every kept cell that reaches
                                                 this branch is one the file fills in nowhere else, so
                                                 there is nothing here for the user to decide. --}}
                                            'text-muted fst-italic' => $cell['state'] === 'kept',
                                        ])
                                            @if ($cell['state'] === 'changed') title="Replaces {{ $cell['current'] }}" @endif
                                            @if ($cell['state'] === 'error') title="{{ $cell['error'] }}" @endif
                                            @if ($cell['state'] === 'kept') title="Left blank in the file &mdash; the worksheet keeps {{ $cell['current'] }}" @endif>
                                            @switch ($cell['state'])
                                                @case('skip')      &mdash; @break
                                                @case('error')     ! @break
                                                @case('kept')      {{ $cell['current'] }} @break
                                                @default           {{ number_format($cell['value'], 2) }}
                                            @endswitch
                                        </td>
                                    @endif
                                @endforeach
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        </div>
        <div class="card-footer d-flex justify-content-between align-items-center flex-wrap gap-2">
            <a class="btn btn-outline-secondary" href="{{ route('tracking.import.create', $year) }}">Start Over</a>
            <span class="text-muted small">
                &mdash; means the file left that month blank and the worksheet holds nothing there.
                <em>Italic</em> figures were left blank in the file and stay on the worksheet &mdash;
                <em class="text-info">blue</em> where your file fills that month in on another row.
                <strong>Click a blue figure</strong> to write 0.00 over it instead of keeping it.
            </span>
            <button type="submit" class="btn btn-primary" @disabled(empty($rows))>Import Checked Rows</button>
        </div>
    </div>
</form>

{{-- Outside the commit form — forms can't nest --}}
<x-new-category-modal :groups="$groups" />
</div>
@endsection
