@extends('layouts.guest')

@section('title', 'Finuoso: Reset password')

@section('content')
    <div class="card shadow-sm">
        <div class="card-body p-4">
            <h1 class="h5 card-title text-center mb-4">Reset your password</h1>

            <p class="text-body-secondary small">Enter your email and we'll send you a password reset link.</p>

            @if (session('status'))
                <div class="alert alert-success">{{ session('status') }}</div>
            @endif

            @error('email')
                <div class="alert alert-danger">{{ $message }}</div>
            @enderror

            <form method="post" action="{{ route('password.email') }}">
                @csrf

                <div class="mb-3">
                    <label for="email" class="form-label">Email address</label>
                    <input type="email" class="form-control @error('email') is-invalid @enderror"
                           id="email" name="email" value="{{ old('email') }}"
                           required autofocus autocomplete="username">
                </div>

                <button type="submit" class="btn btn-primary w-100">Email password reset link</button>
            </form>

            <div class="text-center mt-3">
                <a href="{{ route('login') }}" class="small">Back to sign in</a>
            </div>
        </div>
    </div>
@endsection
