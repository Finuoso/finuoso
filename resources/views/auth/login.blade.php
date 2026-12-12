@extends('layouts.guest')

@section('title', 'Finuoso: Sign in')

@section('content')
    <div class="card shadow-sm">
        <div class="card-body p-4">
            <h1 class="h5 card-title text-center mb-4">Sign in</h1>

            @if (session('status'))
                <div class="alert alert-success">{{ session('status') }}</div>
            @endif

            {{-- A fresh install has nobody to sign in as; point at first-run setup
                 (App\Support\FirstRunSetup) rather than leave a dead form. --}}
            @if (\App\Support\FirstRunSetup::isOpen())
                <div class="alert alert-info">
                    This install has no administrator yet.
                    <a href="{{ route('setup.show') }}" class="alert-link text-nowrap">Finish setting up Finuoso</a>.
                </div>
            @endif

            {{-- A deliberate, kept-out-of-band sign-out from resources/js/idle-session.js,
                 distinct from the page_expired flash: that one reports a form that failed to
                 post, this one reports a session the app closed on purpose before that could
                 happen. Query-param driven rather than a flash, since the session that would
                 carry a flash is the one that just died. --}}
            @if (request('reason') === 'idle-timeout')
                <div class="alert alert-warning">
                    You were signed out after being idle for a while. Sign in again to continue.
                </div>
            @endif

            @error('email')
                <div class="alert alert-danger">{{ $message }}</div>
            @enderror

            <x-session-expiry-warning />

            <form method="post" action="{{ route('login') }}">
                @csrf

                <div class="mb-3">
                    <label for="email" class="form-label">Email address</label>
                    <input type="email" class="form-control @error('email') is-invalid @enderror"
                           id="email" name="email" value="{{ old('email') }}"
                           required autofocus autocomplete="username webauthn">
                </div>

                <div class="mb-3">
                    <label for="password" class="form-label">Password</label>
                    <input type="password" class="form-control @error('password') is-invalid @enderror"
                           id="password" name="password" required autocomplete="current-password">
                    @error('password')
                        <div class="invalid-feedback">{{ $message }}</div>
                    @enderror
                </div>

                <div class="mb-3 form-check">
                    <input type="checkbox" class="form-check-input" id="remember" name="remember">
                    <label class="form-check-label" for="remember">Remember me</label>
                </div>

                <button type="submit" class="btn btn-primary w-100">Sign in</button>
            </form>

            <div class="d-none" id="altSignIn">
                <div class="d-flex align-items-center my-3">
                    <hr class="flex-grow-1"><span class="px-2 small text-body-secondary">or</span><hr class="flex-grow-1">
                </div>

                @if (config('services.google.client_id'))
                    <a href="{{ route('social.redirect', 'google') }}" class="btn btn-outline-secondary w-100 mb-2">
                        Sign in with Google
                    </a>
                @endif

                <button type="button" class="btn btn-outline-secondary w-100 d-none" id="passkeyLogin">
                    Sign in with a passkey
                </button>
                <div class="alert alert-danger d-none mt-2 mb-0" id="passkeyError"></div>
            </div>

            <div class="text-center mt-3">
                <a href="{{ route('password.request') }}" class="small">Forgot your password?</a>
            </div>
        </div>
    </div>
@endsection

@push('scripts')
<script type="module" @cspNonce>
    const googleEnabled = @json((bool) config('services.google.client_id'));
    const passkeysOk = window.passkeys.supported();

    if (googleEnabled || passkeysOk) {
        document.getElementById('altSignIn').classList.remove('d-none');
    }

    if (passkeysOk) {
        const button = document.getElementById('passkeyLogin');
        const errorEl = document.getElementById('passkeyError');
        button.classList.remove('d-none');

        button.addEventListener('click', async () => {
            errorEl.classList.add('d-none');
            button.disabled = true;
            try {
                // The server decides where a passkey sign-in lands (it honours the
                // intended URL, then the user's landing-page preference), so follow
                // what it returns rather than assuming the home route.
                window.location.assign(await window.passkeys.login());
            } catch {
                errorEl.textContent = 'Passkey sign-in failed or was canceled.';
                errorEl.classList.remove('d-none');
                button.disabled = false;
            }
        });
    }
</script>
@endpush
