@extends('layouts.app')

@section('title', 'Finuoso: Invitations')

@section('content')
    <div class="row justify-content-center">
        <div class="col-lg-8">
            <h1 class="h3 mt-3 mb-4">Invitations</h1>

            @if (session('inviteUrl'))
                <div class="alert alert-info">
                    <p class="mb-1">Share this link with the invitee (it was also emailed):</p>
                    <input type="text" class="form-control font-monospace" readonly
                           id="inviteUrl" value="{{ session('inviteUrl') }}">
                </div>
            @endif

            @error('email')
                <div class="alert alert-danger text-center">{{ $message }}</div>
            @enderror

            <div class="card mb-4">
                <div class="card-header">Invite someone</div>
                <div class="card-body">
                    <form method="post" action="{{ route('settings.invitations.store') }}" class="row g-2">
                        @csrf
                        <div class="col-sm-8">
                            <label for="email" class="visually-hidden">Email address</label>
                            <input type="email" class="form-control" id="email" name="email"
                                   value="{{ old('email') }}" placeholder="person@example.com" required>
                        </div>
                        <div class="col-sm-4 d-grid">
                            <button type="submit" class="btn btn-primary">Send invitation</button>
                        </div>
                    </form>
                </div>
            </div>

            <div class="card">
                <div class="card-header">Sent invitations</div>
                <div class="table-responsive">
                    <table class="table table-hover align-middle mb-0 table-stack">
                        <thead>
                            <tr>
                                <th>Email</th>
                                <th>Invited by</th>
                                <th>Expires</th>
                                <th>Status</th>
                                <th class="text-end">Actions</th>
                            </tr>
                        </thead>
                        <tbody>
                            @forelse ($invitations as $invitation)
                                <tr>
                                    <td class="text-break">{{ $invitation->email }}</td>
                                    <td class="stack-half" data-label="Invited by">{{ $invitation->inviter?->name ?? '—' }}</td>
                                    <td class="stack-half" data-label="Expires">{{ App\Support\UserClock::local($invitation->expires_at)->toFormattedDateString() }}</td>
                                    <td>
                                        @switch($invitation->status())
                                            @case('Accepted')
                                                <span class="badge text-bg-success">Accepted</span>
                                                @break
                                            @case('Expired')
                                                <span class="badge text-bg-secondary">Expired</span>
                                                @break
                                            @default
                                                <span class="badge text-bg-info">Pending</span>
                                        @endswitch
                                    </td>
                                    <td class="text-end stack-actions">
                                        @if ($invitation->accepted_at === null)
                                            <form method="post"
                                                  action="{{ route('settings.invitations.destroy', $invitation) }}">
                                                @csrf
                                                @method('DELETE')
                                                <button type="submit" class="btn btn-outline-danger btn-sm">Revoke</button>
                                            </form>
                                        @endif
                                    </td>
                                </tr>
                            @empty
                                <tr>
                                    <td colspan="5" class="text-center text-body-secondary py-4">
                                        No invitations yet — invite your first user above.
                                    </td>
                                </tr>
                            @endforelse
                        </tbody>
                    </table>
                </div>
            </div>
        </div>
    </div>
@endsection

@push('scripts')
{{-- Select the whole invite URL on focus, so it is one click and a copy rather
     than a drag across a long token. It was an onfocus attribute until the CSP
     work: an event-handler attribute is inline script and cannot carry a nonce,
     which is the one thing that would have kept 'unsafe-inline' in script-src. --}}
<script type="module" @cspNonce>
    document.getElementById('inviteUrl')?.addEventListener('focus', (event) => event.target.select());
</script>
@endpush
