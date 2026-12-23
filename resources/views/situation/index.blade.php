@extends('layouts.app')

@section('title', 'Finuoso: Your Situation')

@section('content')
<x-page-header title="Your Situation">
    <p class="lead">What is true of you, kept in one place so every tool can use it. Everything here is
        optional, and a tool that needs something will ask you for just that.
        <x-help-link key="your-situation" label="How this is used" class="p-0 align-baseline" /></p>
</x-page-header>

<x-flash-errors />

@foreach ($sections as $section)
    <div class="card mb-4 scroll-anchor" id="{{ $section->value }}">
        <div class="card-header">{{ $section->label() }}</div>
        <div class="card-body">
            <form method="post" action="{{ route('situation.update') }}">
                @csrf
                @method('PUT')
                @include('situation._fields', [
                    'facts' => $section->facts($situation, $plan),
                    'prefix' => $section->value,
                ])
                @if ($section->uses() !== [])
                    <ul class="small text-body-secondary mt-3 mb-0 ps-3">
                        @foreach ($section->uses() as $use)
                            <li>{{ $use }}</li>
                        @endforeach
                    </ul>
                @endif
                <button type="submit" class="btn btn-primary mt-3">Save</button>
            </form>
        </div>
    </div>
@endforeach
@endsection
