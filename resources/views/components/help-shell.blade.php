{{--
    A help page's body, with the table of contents beside it when the reader has
    asked for it (help/_contents-button). Every chapter and every topic, in the
    order the index and the chapter pages use (HelpRegistry::byCategory()), the
    page being read marked as current.

    The panel takes its own column and the article narrows to make room, rather
    than sliding over it the way an offcanvas would: the point is reading the
    two side by side. Drawn always and shown by one class, show-contents, which
    the server renders from the reader's preference and view-prefs.js flips —
    the view-preference rule. Below lg the class is ignored and the page is one
    column. See the contents rule in docs/help-rules.md.

    $contents: HelpRegistry::byCategory(). $currentTopic: the topic key being
    read, or null on a chapter page. $currentChapter: the chapter of the page.
--}}
@props(['contents', 'currentTopic' => null, 'currentChapter'])

<div id="helpLayout"
     class="help-layout {{ App\Support\ViewPreference::get('help.show_contents') ? 'show-contents' : '' }}">
    <aside class="help-contents">
        <div class="card help-contents-card">
            <div class="card-header">Contents</div>
            <nav class="card-body" aria-label="Help contents">
                @foreach ($contents as $section)
                    @php($isChapter = $currentTopic === null && $section['category'] === $currentChapter)
                    <a class="help-contents-chapter {{ $isChapter ? 'active' : '' }}"
                       href="{{ route('help.chapter', $section['category']) }}"
                       @if ($isChapter) aria-current="page" @endif>{{ $section['category']->label() }}</a>
                    <ul class="list-unstyled">
                        @foreach ($section['topics'] as $topic)
                            <li><a class="{{ $topic->key === $currentTopic ? 'active' : '' }}"
                                   href="{{ route('help.show', $topic->key) }}"
                                   @if ($topic->key === $currentTopic) aria-current="page" @endif>{{ $topic->title }}</a></li>
                        @endforeach
                    </ul>
                @endforeach
            </nav>
        </div>
    </aside>

    <div class="help-main">
        {{ $slot }}
    </div>
</div>
