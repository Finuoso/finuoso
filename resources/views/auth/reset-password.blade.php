@extends('layouts.guest')

@section('title', 'Finuoso: Choose new password')

@section('content')
    <div class="card shadow-sm">
        <div class="card-body p-4">
            <h1 class="h5 card-title text-center mb-4">Choose a new password</h1>

            <form method="post" action="{{ route('password.update') }}">
                @csrf
                <input type="hidden" name="token" value="{{ $request->route('token') }}">

                <div class="mb-3">
                    <label for="email" class="form-label">Email address</label>
                    <input type="email" class="form-control @error('email') is-invalid @enderror"
                           id="email" name="email" value="{{ old('email', $request->email) }}"
                           required autocomplete="username">
                    @error('email')
                        <div class="invalid-feedback">{{ $message }}</div>
                    @enderror
                </div>

                <div class="mb-3">
                    <label for="password" class="form-label">New password</label>
                    <input type="password" class="form-control @error('password') is-invalid @enderror"
                           id="password" name="password" required autocomplete="new-password"
                           minlength="{{ \App\Support\PasswordPolicy::MIN_LENGTH }}" aria-describedby="password-rule">
                    @error('password')
                        <div class="invalid-feedback">{{ $message }}</div>
                    @enderror
                    @include('partials.password-rule', ['id' => 'password'])
                </div>

                <div class="mb-3">
                    <label for="password_confirmation" class="form-label">Confirm new password</label>
                    <input type="password" class="form-control" id="password_confirmation"
                           name="password_confirmation" required autocomplete="new-password">
                </div>

                <button type="submit" class="btn btn-primary w-100">Reset password</button>
                <div class="form-text text-center">
                    Resetting signs you out everywhere and disconnects your apps.
                </div>
            </form>
        </div>
    </div>
@endsection
