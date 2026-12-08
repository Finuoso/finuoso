@extends('layouts.app')

@section('title', 'Finuoso: Settings — Confirm email address')

@section('content')
    {{-- The page the emailed confirmation link opens. It asks rather than acts,
         because mail scanners fetch links before the reader does; the PUT is the
         change (the email-change rule in docs/user-accounts.md). --}}
    <x-settings-layout title="Security">
        <div class="card mb-4">
            <div class="card-header">Confirm your new email address</div>
            <div class="card-body">
                <p>Change the address you sign in with from <strong>{{ auth()->user()->email }}</strong> to
                    <strong>{{ $change->email }}</strong>?</p>
                <p class="text-body-secondary small">Password resets and Finuoso's email will go to the new address,
                    and we will tell the old one that it changed. Google sign-in and passkeys keep working as they are.</p>
                <form method="post" action="{{ route('settings.security.email.update', $token) }}"
                      class="d-flex flex-wrap gap-2">
                    @csrf
                    @method('PUT')
                    <button type="submit" class="btn btn-primary">Change my email address</button>
                    <a href="{{ route('settings.security') }}" class="btn btn-outline-secondary">Not now</a>
                </form>
            </div>
        </div>
    </x-settings-layout>
@endsection
