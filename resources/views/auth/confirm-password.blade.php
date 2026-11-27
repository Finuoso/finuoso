@extends('layouts.guest')

@section('title', 'Finuoso: Confirm password')

@section('content')
    <div class="card shadow-sm">
        <div class="card-body p-4">
            <h1 class="h5 card-title text-center mb-4">Confirm your password</h1>

            <p class="text-body-secondary small">Please confirm your password before continuing.</p>

            <form method="post" action="{{ route('password.confirm') }}">
                @csrf

                <div class="mb-3">
                    <label for="password" class="form-label">Password</label>
                    <input type="password" class="form-control @error('password') is-invalid @enderror"
                           id="password" name="password" required autofocus autocomplete="current-password">
                    @error('password')
                        <div class="invalid-feedback">{{ $message }}</div>
                    @enderror
                </div>

                <button type="submit" class="btn btn-primary w-100">Confirm</button>
            </form>
        </div>
    </div>
@endsection
