{{--
    Every 4xx without a page of its own — 403, 404, 405, 413 and the rest; 429
    keeps errors/429.blade.php, and a 419 never renders here because
    bootstrap/app.php turns it into a redirect back to the form. Laravel looks
    for errors/{status} first and falls back to this file, so no reader meets
    the stock Symfony page, which has no navbar and no way back into the app.
    Laravel ships its own pages for 401, 402, 403, 404 and 419, and an exact
    status beats this fallback — so each has a one-line file here that hands it
    on (ErrorPagesTest fails if a framework upgrade ships another).

    The layout is chosen, as the 429 page's is: a signed-in reader gets the app
    around the message. A 405, and a 404 for an address no route answers, is
    thrown while the router is still matching — before the web middleware starts
    the session — so even a signed-in reader is drawn the guest layout there;
    the button home lands them back inside. A catch-all GET route was tried to
    put those 404s inside the app, and was taken out: the router then answered
    every POST to an unknown address with a 405, since it now knew a route for
    the path, just not for the method.

    The copy says what happened and whether anything was saved, and never
    prints the exception's own message: that is written for a developer and can
    name a route or a model. The button goes to `home`, never url()->previous(),
    for the Referer reason the 429 page gives.
--}}
@extends(auth()->check() ? 'layouts.app' : 'layouts.guest')

@php
    $status = $exception instanceof \Symfony\Component\HttpKernel\Exception\HttpExceptionInterface
        ? $exception->getStatusCode()
        : 400;
    [$title, $lead, $body] = match ($status) {
        403 => ["You can't open this page", 'Your account does not have access to it.',
            'If you followed a link inside Finuoso to get here, that link should not have been offered to you.'],
        404 => ["We couldn't find that page", 'The link may be out of date, or what it pointed to has been removed.',
            'Nothing is wrong with your data. Head back and pick up from there.'],
        405 => ["That didn't go through", 'Nothing was saved.',
            'The page sent its request in a way this address does not accept. Go back, reload the page you were on and try again.'],
        413 => ['That was too large to send', 'Nothing was saved.',
            'Try a smaller file, or split it into parts.'],
        default => ["That request couldn't be completed", 'Nothing was saved.',
            'Go back, reload the page you were on and try again.'],
    };
@endphp

@section('title', 'Finuoso: '.$title)

@section('content')
    <x-page-header :title="$title" :lead="$lead" />

    {{-- The guest layout already narrows the page to a sign-in card's column, so
         the card fills it there; inside the app it gets a column of its own. --}}
    <div class="{{ auth()->check() ? 'row justify-content-center' : '' }}">
        <div class="{{ auth()->check() ? 'col-12 col-md-8 col-lg-6' : '' }}">
            <div class="card">
                <div class="card-body">
                    <p class="mb-3">{{ $body }}</p>
                    <a href="{{ route('home') }}" class="btn btn-primary">Back to Finuoso</a>
                </div>
            </div>
        </div>
    </div>
@endsection
