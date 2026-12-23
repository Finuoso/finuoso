{{-- Demo mode's banner (finuoso.demo.snapshot). Says what the reader is looking
     at before they try to change it: sample figures, and nothing saved. The month
     rather than a day, because a snapshot is meant to be rebuilt monthly and a day
     would read as weeks stale by the 28th. --}}
@if (config('finuoso.demo.snapshot'))
    <div class="alert alert-info d-flex flex-wrap align-items-center justify-content-between gap-2 mt-3 mb-0 py-2 demo-banner" role="note">
        <span>
            <strong>Demo</strong> &middot; sample data for {{ App\Support\UserClock::today()->format('F Y') }}.
            Look around freely &mdash; nothing you change here is saved.
        </span>
        @if (config('finuoso.demo.home_url'))
            <a class="alert-link" href="{{ config('finuoso.demo.home_url') }}">About Finuoso</a>
        @endif
    </div>
@endif
