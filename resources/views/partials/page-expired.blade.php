{{-- The other half of the TokenMismatchException handler in bootstrap/app.php.
     It flashes `page_expired` rather than `status` because the two mean opposite
     things: `status` is a success and the app layout renders it as a toast, while
     this is a failure report the reader has to act on — and a toast that slides
     away is exactly the wrong shape for "nothing you typed was saved".

     Included by both layouts, the same reasoning as the footer: the redirect can
     land on any page, so this belongs to the layouts rather than to any one view. --}}
@if (session('page_expired'))
    <div class="alert alert-warning alert-dismissible fade show" role="alert">
        {{ session('page_expired') }}
        <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Dismiss"></button>
    </div>
@endif
