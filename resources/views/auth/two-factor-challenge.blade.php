@extends('layouts.guest')

@section('title', 'Finuoso: Two-factor authentication')

@section('content')
    <div class="card shadow-sm" x-data="twoFactorChallenge">
        <div class="card-body p-4">
            <h1 class="h5 card-title text-center mb-4">Two-factor authentication</h1>

            @error('code')
                <div class="alert alert-danger">{{ $message }}</div>
            @enderror
            @error('recovery_code')
                <div class="alert alert-danger">{{ $message }}</div>
            @enderror

            <form method="post" action="{{ route('two-factor.login') }}">
                @csrf

                <div class="mb-3" x-show="enteringCode">
                    <label for="code" class="form-label">Authentication code</label>
                    <input type="text" class="form-control" id="code" name="code"
                           inputmode="numeric" autocomplete="one-time-code" autofocus>
                    <div class="form-text">Enter the code from your authenticator app.</div>
                </div>

                <div class="mb-3" x-show="recovery" x-cloak>
                    <label for="recovery_code" class="form-label">Recovery code</label>
                    {{-- A recovery code is text with no inputmode and can be all
                         digits, so it is the one field that has to opt out of the
                         account-number guard by hand. --}}
                    <input type="text" class="form-control" id="recovery_code" name="recovery_code"
                           autocomplete="off" data-allow-digits>
                    <div class="form-text">Enter one of your emergency recovery codes.</div>
                </div>

                <button type="submit" class="btn btn-primary w-100">Sign in</button>
            </form>

            <div class="text-center mt-3">
                <button type="button" class="btn btn-link btn-sm" x-show="enteringCode"
                        @click="useRecoveryCode">
                    Use a recovery code instead
                </button>
                <button type="button" class="btn btn-link btn-sm" x-show="recovery" x-cloak
                        @click="useAuthenticatorCode">
                    Use an authentication code instead
                </button>
            </div>
        </div>
    </div>
@endsection
