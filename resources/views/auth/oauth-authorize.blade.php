@extends('layouts.guest')

@section('title', 'Finuoso: Allow access')

{{-- Passport's consent screen (Passport::authorizationView in AppServiceProvider).
     Shown on every sign-in, never skipped — OAuthAuthorizationController says why.
     It names the client and every scope in the words config/finuoso.php gives
     them, because that list is the whole of what the user is agreeing to. --}}
@section('content')
    <div class="card shadow-sm">
        <div class="card-body p-4">
            <h1 class="h5 card-title text-center mb-3">Allow {{ $client->name }}?</h1>

            <p class="text-body-secondary small">
                <strong>{{ $client->name }}</strong> is asking to use your Finuoso account,
                signed in as {{ $user->email }}. It will be able to:
            </p>

            @if (count($scopes) === 0)
                <p class="small">See that you are signed in, and nothing else.</p>
            @else
                <ul class="small">
                    @foreach ($scopes as $scope)
                        <li>{{ $scope->description }}</li>
                    @endforeach
                </ul>
            @endif

            <p class="text-body-secondary small">
                Only allow this if you just started signing in from that app yourself.
                You can disconnect it at any time from Settings → Security.
            </p>

            <div class="d-flex gap-2">
                <form method="post" action="{{ route('passport.authorizations.deny') }}" class="flex-fill">
                    @csrf
                    @method('DELETE')
                    <input type="hidden" name="auth_token" value="{{ $authToken }}">
                    <button type="submit" class="btn btn-outline-secondary w-100">Cancel</button>
                </form>

                <form method="post" action="{{ route('passport.authorizations.approve') }}" class="flex-fill">
                    @csrf
                    <input type="hidden" name="auth_token" value="{{ $authToken }}">
                    <button type="submit" class="btn btn-primary w-100">Allow</button>
                </form>
            </div>
        </div>
    </div>
@endsection
