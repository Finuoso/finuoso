@extends($popout ? 'layouts.popout' : 'layouts.app')

@section('title', 'Finuoso: Help')

@section('content')
{{-- The documentation's front page: one card per chapter, in HelpCategory
     declaration order, with empty chapters already dropped by the registry — so
     this view holds no mapping and no ordering of its own.

     It used to list every topic on one page. That read as a table of contents
     to scroll rather than somewhere to start, so the topics moved onto their
     chapter's page and this became the shelf of chapters. --}}
<x-page-header title="Help" class="position-relative"
               lead="What each part of Finuoso is for, and how to get your own figures into it.">
    @unless ($popout)
        @include('help._popout-button')
    @endunless
</x-page-header>

@if ($sections === [])
    <div class="alert alert-secondary">No help topics are available.</div>
@else
    <div class="row row-cols-1 row-cols-md-2 g-3 mb-4">
        @foreach ($sections as $section)
            <div class="col">
                <a class="card card-subordinate h-100 text-decoration-none"
                   href="{{ route('help.chapter', $section['category']) }}">
                    <div class="card-body">
                        <span class="d-block fw-bold">{{ $section['category']->label() }}</span>
                        <span class="d-block small text-body-secondary">{{ $section['category']->description() }}</span>
                        <span class="d-block small text-body-secondary mt-2">{{ count($section['topics']) }} {{ Str::plural('topic', count($section['topics'])) }}</span>
                    </div>
                </a>
            </div>
        @endforeach
    </div>
@endif
@endsection
