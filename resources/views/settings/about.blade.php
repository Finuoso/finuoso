@extends('layouts.app')

@section('title', 'Finuoso: Settings — About')

@section('content')
    <x-settings-layout title="About">
        <div class="card mb-4">
            <div class="card-header d-flex justify-content-between align-items-center">
                <span>Finuoso</span>
                @if ($about['prerelease'])
                    <span class="badge text-bg-warning">Pre-release</span>
                @endif
            </div>
            <div class="card-body">
                <p class="mb-3">
                    A personal-finance workspace: plan a budget for the year, track what you
                    actually spend against it, and project the longer arc — savings goals, debt
                    payoff, retirement, life-insurance cover, and choosing a health plan.
                </p>
                <dl class="row mb-0 small">
                    <dt class="col-sm-3 text-body-secondary">Version</dt>
                    <dd class="col-sm-9">{{ $about['version'] }}</dd>
                </dl>
            </div>
        </div>

        {{-- The license notice the footer no longer carries. It describes the
             software, the same on every install, and says nothing about what
             running this one costs, which is the terms' business. --}}
        <div class="card mb-4" id="aboutLicense">
            <div class="card-header">License</div>
            <div class="card-body">
                <p>
                    Finuoso is free software: you can use, study, share and change it under the
                    terms of the GNU Affero General Public License, version 3
                    (<code>AGPL-3.0-only</code>). Copyright &copy; {{ now()->year }} Finuoso Labs, LLC.
                </p>
                <p>
                    It comes with no warranty, to the extent the law allows. Finuoso is built on
                    other open-source software, each part under its own license; those notices
                    are kept with the source code.
                </p>
                <ul class="list-unstyled mb-0">
                    <li><a href="{{ App\Support\SourceCode::url() }}" target="_blank" rel="noopener noreferrer">Source code for this version</a></li>
                    <li><a href="{{ App\Support\SourceCode::LICENSE_URL }}" target="_blank" rel="noopener noreferrer">The full license text</a></li>
                </ul>
            </div>
        </div>

        @php
            $links = array_filter($about['links'], fn ($link) => $link['url'] !== '');
        @endphp
        @if ($links !== [])
            <div class="card mb-4">
                <div class="card-header">Policies and support</div>
                <ul class="list-group list-group-flush">
                    @foreach ($links as $link)
                        <li class="list-group-item">
                            <a href="{{ $link['url'] }}" target="_blank" rel="noopener noreferrer">
                                {{ $link['label'] }}
                            </a>
                        </li>
                    @endforeach
                </ul>
            </div>
        @endif

        <div class="card mb-4">
            <div class="card-header">What's new</div>
            <div class="card-body">
                @forelse ($about['changelog'] as $release)
                    <div class="@if (! $loop->last) mb-4 @endif">
                        <h6 class="mb-2">{{ $release['version'] }}</h6>
                        <ul class="mb-0">
                            @foreach ($release['notes'] as $note)
                                <li>{{ $note }}</li>
                            @endforeach
                        </ul>
                    </div>
                @empty
                    <p class="text-body-secondary mb-0">
                        No releases yet — Finuoso is still pre-release. Once there is a first
                        version to announce, what changed in each one will be listed here.
                    </p>
                @endforelse
            </div>
        </div>
    </x-settings-layout>
@endsection
