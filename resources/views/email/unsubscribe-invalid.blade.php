{{-- An unsubscribe link whose signature does not check out, or whose account
     is gone: EmailUnsubscribeController. --}}
@extends('layouts.guest')

@section('title', 'Finuoso: Email preferences')

@section('content')
    <div class="card shadow-sm">
        <div class="card-body p-4">
            <h1 class="h5 card-title text-center mb-3">This link doesn't work</h1>
            <p class="mb-0">
                It may have been cut short when it was copied. You can still change which emails
                Finuoso sends you under <a href="{{ route('settings.general') }}">Settings → General</a>.
            </p>
        </div>
    </div>
@endsection
