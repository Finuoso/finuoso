@extends($popout ? 'layouts.popout' : 'layouts.app')

@section('title', 'Finuoso: '.$topic->title)

@section('content')
{{-- One help topic as a page. The same article the modal shows, which is the
     point — there is one URL per topic, and this is it.

     .help-article styles the rendered Markdown and fills the card; the body is
     HTML produced by HelpParser from an in-repo file, which is why it is echoed
     unescaped here and nowhere else in the app does that. --}}
<x-page-header :title="$topic->title" :lead="$topic->summary" class="position-relative">
    @include('help._contents-button')
    @unless ($popout)
        @include('help._popout-button', ['return' => $topic->ctaLink()['url'] ?? null])
    @endunless
</x-page-header>

<x-help-shell :contents="$contents" :current-topic="$topic->key" :current-chapter="$topic->category">
    @include('help._trail', ['crumbs' => [
        ['label' => 'Help', 'url' => route('help.index')],
        ['label' => $topic->category->label(), 'url' => route('help.chapter', $topic->category)],
    ]])

    <div class="card mb-4">
        <div class="card-body help-article">
            {!! $topic->body !!}
        </div>

        @if ($topic->ctaLink())
            <div class="card-footer">
                <a class="btn btn-primary" href="{{ $topic->ctaLink()['url'] }}">{{ $topic->ctaLink()['label'] }}</a>
            </div>
        @endif
    </div>

    @if ($related !== [])
        <div class="card mb-4">
            <div class="card-header">Read next</div>
            <ul class="list-group list-group-flush">
                @foreach ($related as $item)
                    <li class="list-group-item">
                        <a class="text-decoration-none" href="{{ $item['url'] }}">{{ $item['title'] }}</a>
                    </li>
                @endforeach
            </ul>
        </div>
    @endif

    <p class="text-center text-muted small">
        <a href="{{ route('help.chapter', $topic->category) }}">More in {{ $topic->category->label() }}</a>
        · <a href="{{ route('help.index') }}">All help chapters</a>
    </p>
</x-help-shell>
@endsection
