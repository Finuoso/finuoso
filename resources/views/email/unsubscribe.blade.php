{{-- The page an email's unsubscribe link opens: EmailUnsubscribeController.
     Opening it writes nothing; the button does (the unsubscribe rule). --}}
@extends('layouts.guest')

@section('title', 'Finuoso: Email preferences')

@section('content')
    <div class="card shadow-sm">
        <div class="card-body p-4">
            @if ($done === 'unsubscribed')
                <h1 class="h5 card-title text-center mb-3">You're unsubscribed</h1>
                <p>Finuoso won't email you {{ $list->noun() }} any more.</p>
            @elseif ($done === 'resubscribed')
                <h1 class="h5 card-title text-center mb-3">You're subscribed again</h1>
                <p>Finuoso will email you {{ $list->noun() }} again.</p>
            @elseif ($subscribed)
                <h1 class="h5 card-title text-center mb-3">Unsubscribe?</h1>
                <p>Stop emailing you {{ $list->noun() }}?</p>
            @else
                <h1 class="h5 card-title text-center mb-3">Already unsubscribed</h1>
                <p>Finuoso already doesn't email you {{ $list->noun() }}.</p>
            @endif

            <form method="post" action="{{ $action }}">
                @csrf
                @if ($subscribed)
                    <button type="submit" class="btn {{ $done === null ? 'btn-primary' : 'btn-outline-secondary' }} w-100">
                        Unsubscribe
                    </button>
                @else
                    <input type="hidden" name="resubscribe" value="1">
                    <button type="submit" class="btn btn-outline-secondary w-100">Resubscribe</button>
                @endif
            </form>

            <p class="text-body-secondary small mt-3 mb-0">
                Change your preferences under <a href="{{ route('settings.general') }}">Settings → General</a>.
            </p>
        </div>
    </div>
@endsection
