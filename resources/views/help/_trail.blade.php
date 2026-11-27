{{-- The way back up from a help page: the shelf of chapters, then the chapter.
     Ancestors only, every one a link. The page itself is the title just above,
     so naming it here as well would only say it twice. Under the header, at
     the content's left edge, where the reader's eye starts the article.

     Needed once the menu's Help began landing readers deep in an article: the
     only other way back up is the line at the foot of the page. Inside the
     pop-out these are ordinary help links, so help-popout.js keeps them in the
     window like every other one.

     $crumbs: list of label + url pairs, outermost first. --}}
<nav class="help-trail" aria-label="Help sections">
    <ol class="breadcrumb">
        @foreach ($crumbs as $crumb)
            <li class="breadcrumb-item"><a href="{{ $crumb['url'] }}">{{ $crumb['label'] }}</a></li>
        @endforeach
    </ol>
</nav>
