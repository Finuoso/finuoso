{{--
    Too many requests. Reached two ways, which is why the layout is chosen
    rather than fixed: the `expensive-page` and `retirement-simulation`
    limiters, which only signed-in users can trip, and the 300/min `web`
    backstop, which sits on the guest routes too — a guest rendering
    layouts.app would hit a navbar that reads auth()->user().

    It exists because resources/views/errors/ did not: without it a reader who
    loads the debt Overview a few too many times gets the stock Symfony page,
    which reads like the site is down rather than like the site is busy.

    The button goes to `home` rather than url()->previous(), which falls back to
    the Referer header — the same off-site hazard the 419 handler was fixed for
    in 2026-09. It is only an href here rather than a redirect, but a "Go back"
    button pointing wherever a crafted request asked is not worth the sentence
    it saves.
--}}
@extends(auth()->check() ? 'layouts.app' : 'layouts.guest')

@section('title', 'Finuoso: One moment')

@php
    $retryAfter = $exception instanceof \Symfony\Component\HttpKernel\Exception\HttpException
        ? (int) ($exception->getHeaders()['Retry-After'] ?? 0)
        : 0;
@endphp

@section('content')
    <x-page-header
        title="One moment"
        lead="That page is being worked out faster than it can be computed." />

    <div class="row justify-content-center">
        <div class="col-12 col-md-8 col-lg-6">
            <div class="card">
                <div class="card-body">
                    <p class="mb-3">
                        Nothing is wrong and nothing was lost. This one asks a lot of the
                        server each time it is drawn, so it is worked out a few times a
                        minute rather than on every request.
                    </p>
                    @if ($retryAfter > 0)
                        <p class="text-body-secondary mb-3">
                            Try again in about {{ $retryAfter }}
                            {{ \Illuminate\Support\Str::plural('second', $retryAfter) }}.
                        </p>
                    @endif
                    <a href="{{ route('home') }}" class="btn btn-primary">Back to Finuoso</a>
                </div>
            </div>
        </div>
    </div>
@endsection
