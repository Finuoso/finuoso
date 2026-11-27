@extends($popout ? 'layouts.popout' : 'layouts.app')

@section('title', 'Finuoso: '.$chapter->label())

@section('content')
{{-- One help chapter. The layout the retired /import hub had, because it read
     better than the one long list it replaced: the chapter's overview topic as
     the lead-in, its topics as rows, and siblings of one kind (the source apps,
     the line-item kinds) as a grid of names — HelpRegistry::chapter() does the
     sorting, so this view holds no ordering of its own.

     Each row carries its topic's own call to action beside Read, which is what
     makes the chapter a place to act from and not only an index. --}}
<x-page-header :title="$chapter->label()" :lead="$chapter->description()" class="position-relative">
    @include('help._contents-button')
    @unless ($popout)
        @include('help._popout-button')
    @endunless
</x-page-header>

<x-help-shell :contents="$contents" :current-chapter="$chapter">
    @include('help._trail', ['crumbs' => [
        ['label' => 'Help', 'url' => route('help.index')],
    ]])

    @if ($overview)
        <div class="alert alert-secondary">
            <p class="mb-1"><strong>{{ $overview->title }}</strong></p>
            <p class="mb-0 small">{{ $overview->summary }}
                <a class="alert-link" href="{{ route('help.show', $overview->key) }}">Start here</a>.</p>
        </div>
    @endif

    @if ($topics !== [])
        @if ($groups !== [])
            <h2 class="h5 mb-3">Topics</h2>
        @endif

        @foreach ($topics as $topic)
            <div class="card card-subordinate mb-3">
                <div class="card-header d-flex flex-wrap justify-content-between align-items-center gap-2">
                    <span>
                        <a class="fw-bold text-decoration-none"
                           href="{{ route('help.show', $topic->key) }}">{{ $topic->title }}</a>
                        <span class="d-block small text-body-secondary">{{ $topic->summary }}</span>
                    </span>
                    <span class="d-flex flex-wrap align-items-center gap-2">
                        @if ($topic->ctaLink())
                            <a class="btn btn-sm btn-outline-secondary"
                               href="{{ $topic->ctaLink()['url'] }}">{{ $topic->ctaLink()['label'] }}</a>
                        @endif
                        <a class="btn btn-sm btn-primary" href="{{ route('help.show', $topic->key) }}">Read</a>
                    </span>
                </div>
            </div>
        @endforeach
    @endif

    @foreach ($groups as $label => $members)
        <h2 class="h5 mb-3 {{ $loop->first && $topics !== [] ? 'mt-4' : '' }}">{{ $label }}</h2>
        <div class="row row-cols-1 row-cols-sm-2 row-cols-lg-3 g-3 mb-4">
            @foreach ($members as $topic)
                <div class="col">
                    <a class="card card-subordinate h-100 text-decoration-none"
                       href="{{ route('help.show', $topic->key) }}">
                        <div class="card-body">
                            <span class="d-block fw-bold">{{ $topic->title }}</span>
                            <span class="d-block small text-body-secondary">{{ $topic->summary }}</span>
                        </div>
                    </a>
                </div>
            @endforeach
        </div>
    @endforeach

    <p class="text-center text-muted small">
        <a href="{{ route('help.index') }}">All help chapters</a>
    </p>
</x-help-shell>
@endsection
