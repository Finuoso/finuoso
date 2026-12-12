@extends('layouts.guest')

@section('title', 'Finuoso: Set up')

@section('content')
    <div class="card shadow-sm">
        <div class="card-body p-4">
            <h1 class="h5 card-title text-center mb-4">Set up Finuoso</h1>

            <p class="text-body-secondary small">
                This creates the administrator: the account that invites everyone else.
                The setup code was printed when Finuoso started. To see it again, run
                <code>docker compose logs release</code> on the machine Finuoso runs on.
            </p>

            <form method="post" action="{{ route('setup.store') }}">
                @csrf

                <div class="mb-3">
                    <label for="setup_code" class="form-label">Setup code</label>
                    <input type="text" class="form-control font-monospace @error('setup_code') is-invalid @enderror"
                           id="setup_code" name="setup_code" value="{{ old('setup_code') }}"
                           required autofocus autocomplete="off" spellcheck="false"
                           placeholder="XXXX-XXXX-XXXX">
                    @error('setup_code')
                        <div class="invalid-feedback">{{ $message }}</div>
                    @enderror
                </div>

                <div class="mb-3">
                    <label for="name" class="form-label">Your name</label>
                    <input type="text" class="form-control @error('name') is-invalid @enderror"
                           id="name" name="name" value="{{ old('name') }}"
                           required autocomplete="name">
                    @error('name')
                        <div class="invalid-feedback">{{ $message }}</div>
                    @enderror
                </div>

                <div class="mb-3">
                    <label for="email" class="form-label">Email address</label>
                    <input type="email" class="form-control @error('email') is-invalid @enderror"
                           id="email" name="email" value="{{ old('email') }}"
                           required autocomplete="username">
                    <div class="form-text">Password resets and alerts are sent here.</div>
                    @error('email')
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

                <button type="submit" class="btn btn-primary w-100">Create my account</button>
            </form>
        </div>
    </div>
@endsection
