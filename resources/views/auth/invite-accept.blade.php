@extends('layouts.guest')

@section('title', 'Finuoso: Accept invitation')

@section('content')
    <div class="card shadow-sm">
        <div class="card-body p-4">
            <h1 class="h5 card-title text-center mb-4">Create your account</h1>

            <p class="text-body-secondary small">
                You've been invited to Finuoso. This account will use
                <strong>{{ $invitation->email }}</strong>.
            </p>

            @error('social')
                <div class="alert alert-danger">{{ $message }}</div>
            @enderror

            <form method="post" action="{{ route('invite.store', $token) }}">
                @csrf

                <div class="mb-3">
                    <label for="name" class="form-label">Your name</label>
                    <input type="text" class="form-control @error('name') is-invalid @enderror"
                           id="name" name="name" value="{{ old('name') }}"
                           required autofocus autocomplete="name">
                    @error('name')
                        <div class="invalid-feedback">{{ $message }}</div>
                    @enderror
                </div>

                <div class="mb-3">
                    <label for="password" class="form-label">Password</label>
                    <input type="password" class="form-control @error('password') is-invalid @enderror"
                           id="password" name="password" required autocomplete="new-password"
                           minlength="{{ \App\Support\PasswordPolicy::MIN_LENGTH }}" aria-describedby="password-rule">
                    @error('password')
                        <div class="invalid-feedback">{{ $message }}</div>
                    @enderror
                    @include('partials.password-rule', ['id' => 'password'])
                </div>

                <div class="mb-3">
                    <label for="password_confirmation" class="form-label">Confirm password</label>
                    <input type="password" class="form-control" id="password_confirmation"
                           name="password_confirmation" required autocomplete="new-password">
                </div>

                {{-- The agreement, said where it is made: beside the one button that
                     makes it. Where this instance offers Google sign-in, the Google
                     option below creates the account just as surely, so the sentence
                     names it; where it does not, the sentence names no option the page
                     lacks. Each name links only when the instance publishes that
                     document — the footer's filter, read by label as
                     AccountSuspension reads Support. --}}
                @php
                    $legal = collect(config('finuoso.about.links', []))
                        ->filter(fn ($link) => ($link['url'] ?? '') !== '')
                        ->pluck('url', 'label');
                @endphp
                <p class="small text-body-secondary" id="invite-agreement">
                    By creating an account,
                    @if (config('services.google.client_id'))
                        with a password or with Google,
                    @endif
                    you agree to the
                    @if ($legal->has('Terms of service'))
                        <a href="{{ $legal['Terms of service'] }}" target="_blank" rel="noopener">Terms of service</a>
                    @else
                        Terms of service
                    @endif
                    and confirm that you are at least 18 years old. The
                    @if ($legal->has('Privacy policy'))
                        <a href="{{ $legal['Privacy policy'] }}" target="_blank" rel="noopener">Privacy policy</a>
                    @else
                        Privacy policy
                    @endif
                    says what is kept and who can see it.
                </p>

                <button type="submit" class="btn btn-primary w-100" aria-describedby="invite-agreement">Create account</button>
            </form>

            @if (config('services.google.client_id'))
                <div class="d-flex align-items-center my-3">
                    <hr class="flex-grow-1"><span class="px-2 small text-body-secondary">or</span><hr class="flex-grow-1">
                </div>
                <a href="{{ route('invite.google', $token) }}" class="btn btn-outline-secondary w-100">
                    Continue with Google
                </a>
                <p class="small text-body-secondary text-center mt-2 mb-0">
                    The Google account must use {{ $invitation->email }}.
                </p>
            @endif
        </div>
    </div>
@endsection
