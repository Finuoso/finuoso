{{-- Readable signed in or out: an invitee reads the privacy policy before they
     have an account, and a user reads it from the About page afterwards. The
     layout follows whoever is looking, so the second case keeps its navigation. --}}
@extends(auth()->check() ? 'layouts.app' : 'layouts.guest')

@section('title', 'Finuoso: '.$title)

{{-- Read only by layouts.guest, which otherwise sizes its column for a sign-in
     card — at that width a policy renders about 230px across. Handing the whole
     row over lets the inner row below set the measure for *both* layouts, so a
     document reads the same signed in or out rather than at two widths. --}}
@section('guest-column', 'col-12')

@section('content')
    <div class="row justify-content-center">
        <div class="col-12 col-lg-10 col-xl-8">
            <div class="help-topic legal-document mt-3 mb-5">
                {!! $body !!}

                <hr class="mt-5">
                <p class="text-body-secondary small mb-0">
                    Last updated {{ $updated->format('j F Y') }}.
                    @guest
                        <a href="{{ route('login') }}">Back to sign in</a>.
                    @else
                        <a href="{{ route('settings.about') }}">Back to About</a>.
                    @endguest
                </p>
            </div>
        </div>
    </div>
@endsection
