@extends('layouts.app')

@section('title', 'Finuoso: People')

@section('content')
{{--
    The operator's lever over an existing account. Outside the settings tab
    shell, the invitations shape.

    What this page shows is bounded by App\Support\AdminUserRow, not by what is
    convenient to render here: identity and account state, never a column of the
    domain tables and never a count of one. Read that class before adding a
    column to this table — the bound is the point of it, and AdminSurfaceTest
    reads its allowlist literally.
--}}
    <div class="row justify-content-center">
        <div class="col-lg-10">
            <h1 class="h3 mt-3 mb-1">People</h1>
            <p class="text-body-secondary mb-4">
                Everyone with an account here. Suspending closes an account's doors and signs it
                out everywhere; nothing is deleted and reinstating restores it whole.
            </p>

            @error('user')
                <div class="alert alert-danger">{{ $message }}</div>
            @enderror

            @error('admin')
                <div class="alert alert-warning">{{ $message }}</div>
            @enderror

            <div class="card">
                <div class="card-header">Accounts</div>
                <div class="table-responsive">
                    <table class="table table-hover align-middle mb-0 table-stack">
                        <thead>
                            <tr>
                                <th>Name</th>
                                <th>Email</th>
                                <th class="text-center">Admin</th>
                                <th class="text-center">2FA</th>
                                <th>Joined</th>
                                <th>Sessions</th>
                                <th class="text-end">Actions</th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach ($rows as $row)
                                <tr @class(['table-warning' => $row->isSuspended()])>
                                    <td>
                                        {{ $row->name }}
                                        @if ($row->isSuspended())
                                            <span class="badge text-bg-warning ms-1">Suspended</span>
                                        @endif
                                    </td>
                                    <td class="text-break">{{ $row->email }}</td>
                                    <td class="text-center">
                                        @if ($row->isAdmin)
                                            <span class="badge text-bg-secondary">Admin</span>
                                        @endif
                                    </td>
                                    <td class="text-center" data-label="Two-factor">
                                        @if ($row->twoFactorConfirmed)
                                            <span class="badge text-bg-success">On</span>
                                        @else
                                            <span class="badge text-bg-light text-body-secondary">Off</span>
                                        @endif
                                    </td>
                                    <td data-label="Joined">{{ $row->createdAt?->toFormattedDateString() ?? '—' }}</td>
                                    <td data-label="Sessions">
                                        @if ($row->sessionCount === 0)
                                            <span class="text-body-secondary">None</span>
                                        @else
                                            {{ $row->sessionCount }}
                                            <span class="text-body-secondary small d-block">
                                                last seen {{ $row->lastActiveAt?->diffForHumans() }}
                                            </span>
                                        @endif
                                    </td>
                                    <td class="text-end text-nowrap stack-actions">
                                        @if ($row->isSuspended())
                                            <form method="post" class="d-inline"
                                                  action="{{ route('settings.users.reinstate', $row->id) }}"
                                                  data-confirm="Let {{ $row->email }} sign in again?">
                                                @csrf
                                                @method('DELETE')
                                                <button type="submit" class="btn btn-outline-success btn-sm">Reinstate</button>
                                            </form>
                                        @else
                                            {{-- Disabled with the reason as its title, and the controller
                                                 re-checks: a hidden button is not a control. --}}
                                            @if ($row->blockedBecause)
                                                <button type="button" class="btn btn-outline-warning btn-sm" disabled
                                                        title="{{ $row->blockedBecause }}">Suspend</button>
                                            @else
                                                <form method="post" class="d-inline"
                                                      action="{{ route('settings.users.suspend', $row->id) }}"
                                                      data-confirm="Suspend {{ $row->email }}? They will be signed out everywhere and unable to sign back in. Nothing is deleted.">
                                                    @csrf
                                                    <button type="submit" class="btn btn-outline-warning btn-sm">Suspend</button>
                                                </form>
                                            @endif
                                        @endif

                                        @if ($row->sessionCount > 0)
                                            <form method="post" class="d-inline"
                                                  action="{{ route('settings.users.sessions.destroy', $row->id) }}"
                                                  data-confirm="Sign {{ $row->email }} out of every device?">
                                                @csrf
                                                @method('DELETE')
                                                <button type="submit" class="btn btn-outline-secondary btn-sm">Sign out</button>
                                            </form>
                                        @endif
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            </div>

            <p class="text-body-secondary small mt-3 mb-0">
                A suspended account keeps every record it had. If someone needs their data back,
                reinstate them and point them at Settings &rarr; Your data — the export is theirs to take,
                and this page deliberately cannot read it.
            </p>
        </div>
    </div>
@endsection
