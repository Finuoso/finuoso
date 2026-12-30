@extends('layouts.app')

@section('title', 'Finuoso: Settings — Tools')

@section('content')
    <x-settings-layout title="Tools">
        <p class="text-body-secondary">
            The budget, tracking, reports, savings goals, debt advisor and retirement planner are
            always here. The tools below are optional: turn on the ones that fit your household.
            Turning one off only hides it. Everything you entered is kept, and comes back when you
            turn it on again.
        </p>

        @forelse ($modules as $key => $module)
            @php($on = isset($enabled[$key]))
            <div class="card mb-3">
                {{-- A fixed layout per breakpoint, never flex-wrap: wrapping decided
                     from each description's length, so one card's buttons sat
                     beside its text while the next card's dropped below. --}}
                <div class="card-body d-md-flex align-items-start gap-3">
                    <div class="flex-grow-1">
                        <h3 class="h6 mb-1">
                            {{ $module->label() }}
                            @if ($on)
                                <span class="badge text-bg-success ms-1">On</span>
                            @endif
                        </h3>
                        <p class="small text-body-secondary mb-1">{{ $module->description() }}</p>
                        <x-help-link :key="$module->helpKey()" label="About this tool" class="btn-sm p-0" />
                    </div>
                    <div class="d-flex gap-2 align-items-center flex-shrink-0 mt-3 mt-md-0">
                        @if ($on)
                            <a class="btn btn-sm btn-outline-primary" href="{{ route($module->homeRoute()) }}">Open</a>
                            @if (($linked[$key] ?? []) !== [])
                                <button type="button" class="btn btn-sm btn-outline-secondary"
                                        data-bs-toggle="modal" data-bs-target="#releaseModal-{{ $key }}">Turn off</button>
                            @else
                                <form method="post" action="{{ route('settings.tools.update', $key) }}">
                                    @csrf
                                    @method('PUT')
                                    <input type="hidden" name="enabled" value="0">
                                    <button type="submit" class="btn btn-sm btn-outline-secondary">Turn off</button>
                                </form>
                            @endif
                        @else
                            <form method="post" action="{{ route('settings.tools.update', $key) }}">
                                @csrf
                                @method('PUT')
                                <input type="hidden" name="enabled" value="1">
                                <button type="submit" class="btn btn-sm btn-primary">Turn on</button>
                            </form>
                        @endif
                    </div>
                </div>
            </div>
        @empty
            <div class="alert alert-info">This Finuoso does not offer any optional tools.</div>
        @endforelse

        <div class="card">
            <div class="card-header">Menu order</div>
            <div class="card-body pb-2">
                <p class="small text-body-secondary mb-0">
                    Drag to set the order of the Financial Planning menu.
                </p>
            </div>
            <ul class="list-group list-group-flush" data-reorder-url="{{ route('settings.tools.order') }}" data-reorder-mirror="planning">
                @foreach ($menu as $key => $entry)
                    <li class="list-group-item d-flex align-items-center gap-3" data-reorder-id="{{ $key }}">
                        <x-drag-handle :label="$entry['label']" />
                        {{ $entry['label'] }}
                    </li>
                @endforeach
            </ul>
        </div>
    </x-settings-layout>

    {{-- One confirm per tool that something else still reads from, rendered up
         front from Module::linkedRecords() — the General tab's account-release
         shape, so turning a tool off costs no round trip. --}}
    @foreach ($linked as $key => $records)
        @continue($records === [])
        <div class="modal fade" id="releaseModal-{{ $key }}" tabindex="-1" aria-labelledby="releaseModalTitle-{{ $key }}" aria-hidden="true">
            <div class="modal-dialog modal-dialog-scrollable">
                <form class="modal-content" method="post" action="{{ route('settings.tools.update', $key) }}" data-modal-form>
                    @csrf
                    @method('PUT')
                    <input type="hidden" name="enabled" value="0">
                    <input type="hidden" name="release_links" value="1">
                    <div class="modal-header">
                        <h5 class="modal-title" id="releaseModalTitle-{{ $key }}">Turn off {{ $modules[$key]->label() }}?</h5>
                        <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                    </div>
                    <div class="modal-body">
                        <p>Something else in Finuoso still reads from this tool:</p>
                        <ul>
                            @foreach ($records as $record)
                                <li>{{ $record }}</li>
                            @endforeach
                        </ul>
                        <p class="text-body-secondary mb-0">
                            Each one keeps the figure it shows today and stops following this tool.
                            Nothing inside the tool is deleted.
                        </p>
                    </div>
                    <div class="modal-footer">
                        <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
                        <button type="submit" class="btn btn-primary">Release and turn off</button>
                    </div>
                </form>
            </div>
        </div>
    @endforeach
@endsection
