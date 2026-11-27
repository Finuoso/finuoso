{{-- Why the columns below are already filled in — only the borrowed case
     needs saying: a layout saved for this account against this header row is
     a decision being reported, and the Column Mapping card's own collapsed
     title already says so ("using the column layout you saved"). A layout
     borrowed from another account is a guess being offered instead, which is
     why only that branch still gets a banner — and why the card stays open
     for it rather than collapsing. Rendered only on the first screen — see
     the tier comment in ImportController::preview(). --}}
@if ($remembered !== null && $remembered->isBorrowed())
    <div class="alert alert-warning">
        <strong>Check these columns.</strong>
        This file's headings match the ones you import into
        <strong>{{ $remembered->source->name }}</strong>, so its column layout is filled in
        below as a starting point. It has never been used for
        <strong>{{ $account->name }}</strong> though — check the amount especially, since two
        banks can label their columns identically and still disagree about which sign means
        money out. Importing accepts it; changing anything below replaces it.
    </div>
@endif
