@extends('layouts.app')

@section('title', 'Finuoso: Settings — Your data')

@section('content')
    <x-settings-layout title="Your data">
        @error('data')
            <div class="alert alert-warning">{{ $message }}</div>
        @enderror

        <div class="card mb-4">
            <div class="card-header">Take a copy</div>
            <div class="card-body">
                <p class="text-body-secondary">
                    Everything Finuoso holds about you, in {{ count($sections) }} sets of records —
                    your budgets and tracked months, your accounts and transactions, your goals,
                    debts, retirement plan, insurance scenarios and health-plan comparisons, and your
                    own settings.
                    Nothing is left out and nothing is summarized.
                </p>

                <div class="row g-3">
                    <div class="col-md-6">
                        <div class="h-100 border rounded p-3">
                            <h3 class="h6">Spreadsheets</h3>
                            <p class="small text-body-secondary">
                                A zip holding one CSV per kind of record, ready to open in Excel,
                                Numbers or Google Sheets. This is the one to pick if you want to
                                read it.
                            </p>
                            <a class="btn btn-outline-primary" href="{{ route('settings.data.export.csv') }}">
                                Download as spreadsheets
                            </a>
                        </div>
                    </div>
                    <div class="col-md-6">
                        <div class="h-100 border rounded p-3">
                            <h3 class="h6">One JSON file</h3>
                            <p class="small text-body-secondary">
                                The same records as a single structured document, keeping the exact
                                shape they have here. This is the one to pick if another program is
                                going to read it.
                            </p>
                            <a class="btn btn-outline-primary" href="{{ route('settings.data.export.json') }}">
                                Download as JSON
                            </a>
                        </div>
                    </div>
                </div>

                <p class="small text-body-secondary mt-3 mb-0">
                    Neither file contains your password, your two-factor secret or your recovery
                    codes. Those are how you get in rather than records about you, and this is a
                    file that leaves the building.
                </p>
            </div>
        </div>

        {{-- The restore rule in docs/user-accounts.md. The first-run setup links
             here by this card's id. --}}
        <div class="card mb-4" id="restore">
            <div class="card-header">Restore from an export</div>
            <div class="card-body">
                <p class="text-body-secondary">
                    Moving here from another Finuoso, or starting again after closing an account?
                    Upload the JSON file from Your data there. You will see everything it holds before
                    anything is written.
                </p>

                @error('restore')
                    <div class="alert alert-warning">{{ $message }}</div>
                @enderror

                @if ($restoreBlockedBecause)
                    <div class="alert alert-secondary mb-0">{{ $restoreBlockedBecause }}</div>
                @else
                    <form method="post" action="{{ route('settings.data.restore.upload') }}" enctype="multipart/form-data">
                        @csrf
                        <label for="restoreFile" class="form-label">Your exported JSON file</label>
                        <div class="d-flex flex-wrap gap-2">
                            <input type="file" class="form-control w-auto @error('file') is-invalid @enderror"
                                   id="restoreFile" name="file" accept=".json,application/json" required>
                            <button type="submit" class="btn btn-outline-primary">Upload and review</button>
                        </div>
                        @error('file')
                            <div class="invalid-feedback d-block">{{ $message }}</div>
                        @enderror
                    </form>
                    <p class="small text-body-secondary mt-3 mb-0">
                        Bank connections and a linked Google sign-in are not restored: the file holds no
                        credentials, so you reconnect them afterwards.
                    </p>
                @endif
            </div>
        </div>

        <div class="card border-danger">
            <div class="card-header text-danger">Close this account</div>
            <div class="card-body">
                <p class="text-body-secondary">
                    Deleting your account removes every record listed above — permanently, and with
                    no way for anyone here to bring it back. Take a copy first if you might want one.
                </p>

                <p class="small text-body-secondary">
                    {{ config('finuoso.bank_sync.enabled') ? 'Three things outlive the account, and none identifies' : 'Two things outlive the account, and neither identifies' }}
                    what you were doing with it: entries in the sign-in security log, which exists to notice attacks and is
                    not something a request can rewrite, and any invitation you sent to someone who
                    accepted it — that record belongs to them now, and your name comes off it.
                    @if (config('finuoso.bank_sync.enabled'))
                        If you connected a bank, the record of which wording you agreed to and when
                        stays too, with your name, address and browser taken off it.
                    @endif
                </p>

                @if ($blockedBecause)
                    <div class="alert alert-secondary mb-0">{{ $blockedBecause }}</div>
                @else
                    {{-- Also shown outside the modal. A rejected delete comes back as a
                         fresh page load with the dialog closed, so an error that lived
                         only inside it would be invisible until the button was pressed
                         again — and the script below cannot be the only thing standing
                         between the reader and knowing why nothing happened. --}}
                    @error('email')
                        <div class="alert alert-danger">{{ $message }}</div>
                    @enderror
                    <button type="button" class="btn btn-danger" data-bs-toggle="modal"
                            data-bs-target="#deleteAccountModal">
                        Delete my account
                    </button>
                @endif
            </div>
        </div>
    </x-settings-layout>

    @unless ($blockedBecause)
        {{-- Typing the address rather than ticking a box: this is the one action in
             the app with nothing behind it, so it asks for something a misdirected
             click cannot produce. Deliberately not a data-modal-form — that contract
             is for a form that stays on its page, and this one signs you out. --}}
        <div class="modal fade" id="deleteAccountModal" tabindex="-1" aria-hidden="true">
            <div class="modal-dialog">
                <form class="modal-content" method="post" action="{{ route('settings.data.destroy') }}">
                    @csrf
                    @method('DELETE')
                    <div class="modal-header">
                        <h5 class="modal-title">Delete your account</h5>
                        <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                    </div>
                    <div class="modal-body">
                        <p>
                            This deletes every budget, transaction, goal, debt, plan and scenario on
                            this account. It cannot be undone.
                        </p>
                        <label for="deleteAccountEmail" class="form-label">
                            Type <strong>{{ auth()->user()->email }}</strong> to confirm
                        </label>
                        <input type="text" class="form-control @error('email') is-invalid @enderror"
                               id="deleteAccountEmail" name="email" autocomplete="off" required>
                        @error('email')
                            <div class="invalid-feedback">{{ $message }}</div>
                        @enderror
                    </div>
                    <div class="modal-footer">
                        <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
                        <button type="submit" class="btn btn-danger">Delete my account</button>
                    </div>
                </form>
            </div>
        </div>
    @endunless
@endsection

@push('scripts')
@error('email')
<script type="module" @cspNonce>
    // Reopen the dialog on a rejected confirmation, so the reader is back where
    // they were rather than looking at a page that appears to have done nothing.
    window.bootstrap.Modal.getOrCreateInstance(document.getElementById('deleteAccountModal')).show();
    document.getElementById('deleteAccountEmail').focus();
</script>
@enderror
@endpush
