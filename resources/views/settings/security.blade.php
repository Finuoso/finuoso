@extends('layouts.app')

@section('title', 'Finuoso: Settings — Security')

@section('content')
    <x-settings-layout title="Security">
        {{-- The email-change rule (docs/user-accounts.md): a link goes to the new
             address and the change happens only when it is opened while signed in
             here. The form answers the same whether or not a link went out. --}}
        @php $pendingEmail = auth()->user()->emailChange()->valid()->first(); @endphp
        <div class="card mb-4" id="email-address">
            <div class="card-header">Email address</div>
            <div class="card-body">
                @error('email')
                    <div class="alert alert-warning">{{ $message }}</div>
                @enderror
                @if ($errors->updateEmail->has('email') && ! old('email'))
                    <div class="alert alert-warning">{{ $errors->updateEmail->first('email') }}</div>
                @endif

                <p>You sign in, and get password resets, at <strong>{{ auth()->user()->email }}</strong>.</p>

                @if ($pendingEmail)
                    <div class="alert alert-info d-flex flex-wrap justify-content-between align-items-center gap-2">
                        <span>Waiting for you to confirm <strong>{{ $pendingEmail->email }}</strong>: open the
                            link we sent there while signed in here.</span>
                        <form method="post" action="{{ route('settings.security.email.destroy') }}">
                            @csrf
                            @method('DELETE')
                            <button type="submit" class="btn btn-sm btn-outline-secondary">Cancel</button>
                        </form>
                    </div>
                @endif

                <form method="post" action="{{ route('settings.security.email.store') }}">
                    @csrf
                    <div class="mb-3">
                        <label for="new_email" class="form-label">New email address</label>
                        <input type="email" name="email" id="new_email" maxlength="255" value="{{ old('email') }}"
                               class="form-control @if ($errors->updateEmail->has('email') && old('email')) is-invalid @endif"
                               required autocomplete="email">
                        @if ($errors->updateEmail->has('email') && old('email'))
                            <div class="invalid-feedback">{{ $errors->updateEmail->first('email') }}</div>
                        @endif
                    </div>
                    <button type="submit" class="btn btn-primary">Send confirmation link</button>
                    <div class="form-text">
                        We email a link to the new address. Your address changes only when you open it, and we
                        then tell the old address.
                    </div>
                </form>
            </div>
        </div>

        <div class="card mb-4">
            <div class="card-header">Password</div>
            <div class="card-body">
                @if (auth()->user()->password === null)
                    <p class="text-body-secondary">
                        This account signs in with Google or a passkey and has no password yet.
                        Setting one gives you a fallback sign-in method and unlocks actions that
                        require password confirmation (such as enabling two-factor authentication).
                    </p>
                @endif

                <form method="post" action="{{ url('/user/password') }}">
                    @csrf
                    @method('PUT')

                    @if (auth()->user()->password !== null)
                        <div class="mb-3">
                            <label for="current_password" class="form-label">Current password</label>
                            <input type="password" name="current_password" id="current_password"
                                   class="form-control @if ($errors->updatePassword->has('current_password')) is-invalid @endif"
                                   required autocomplete="current-password">
                            @if ($errors->updatePassword->has('current_password'))
                                <div class="invalid-feedback">{{ $errors->updatePassword->first('current_password') }}</div>
                            @endif
                        </div>
                    @endif

                    <div class="mb-3">
                        <label for="new_password" class="form-label">New password</label>
                        <input type="password" name="password" id="new_password"
                               class="form-control @if ($errors->updatePassword->has('password')) is-invalid @endif"
                               required autocomplete="new-password"
                               minlength="{{ \App\Support\PasswordPolicy::MIN_LENGTH }}" aria-describedby="new_password-rule">
                        @if ($errors->updatePassword->has('password'))
                            <div class="invalid-feedback">{{ $errors->updatePassword->first('password') }}</div>
                        @endif
                        @include('partials.password-rule', ['id' => 'new_password'])
                    </div>

                    <div class="mb-3">
                        <label for="new_password_confirmation" class="form-label">Confirm new password</label>
                        <input type="password" name="password_confirmation" id="new_password_confirmation"
                               class="form-control" required autocomplete="new-password">
                    </div>

                    <button type="submit" class="btn btn-primary">
                        {{ auth()->user()->password === null ? 'Set password' : 'Change password' }}
                    </button>
                    <div class="form-text">
                        Saving a password signs you out everywhere else and disconnects your apps.
                        You stay signed in here.
                    </div>
                </form>
            </div>
        </div>

        {{-- id="two-factor" is what RequiresTwoFactorForAdmins redirects to.
             Landing at the top of a settings page and having to find the right
             card is most of the way to the dead end that middleware exists to
             avoid, so the anchor is part of the design rather than polish. --}}
        <div class="card mb-4" id="two-factor">
            @if (session('admin_2fa_required'))
                {{-- Its own flash key rather than `status`, which renders as a
                     success alert — this is not one. --}}
                <div class="alert alert-warning mb-0 rounded-0 rounded-top">
                    {{ session('admin_2fa_required') }}
                </div>
            @endif
            <div class="card-header d-flex justify-content-between align-items-center">
                <span>Two-factor authentication</span>
                @if ($twoFactorEnabled)
                    <span class="badge text-bg-success">Enabled</span>
                @elseif ($twoFactorPending)
                    <span class="badge text-bg-warning">Setup incomplete</span>
                @else
                    <span class="badge text-bg-secondary">Off</span>
                @endif
            </div>
            <div class="card-body">
                <div class="alert alert-danger d-none" id="twoFactorError"></div>

                @if (! $twoFactorEnabled && ! $twoFactorPending)
                    <p class="text-body-secondary">
                        Add a second sign-in step using an authenticator app (such as Google
                        Authenticator, Aegis, or 1Password).
                    </p>
                    <button type="button" class="btn btn-primary btn-wrap" id="enableTwoFactor">
                        Enable two-factor authentication
                    </button>
                @elseif ($twoFactorPending && ! $passwordConfirmed)
                    <p class="text-body-secondary">
                        Two-factor setup was started but not finished. Confirm your password to
                        continue, or cancel the setup.
                    </p>
                    <button type="button" class="btn btn-primary" id="resumeTwoFactor">Continue setup</button>
                    <button type="button" class="btn btn-outline-secondary" id="disableTwoFactor">Cancel setup</button>
                @elseif ($twoFactorPending)
                    <p>
                        Scan the QR code with your authenticator app, then enter the six-digit
                        code it shows to finish enabling two-factor authentication.
                    </p>
                    <div class="p-3 bg-white d-inline-block rounded mb-2">{!! $twoFactorQrSvg !!}</div>
                    <p class="small text-body-secondary">
                        Can't scan? Enter this setup key manually: <code>{{ $twoFactorSetupKey }}</code>
                    </p>
                    <div class="row g-2 align-items-end mb-3">
                        <div class="col-auto">
                            <label for="twoFactorCode" class="form-label">Authentication code</label>
                            <input type="text" class="form-control" id="twoFactorCode"
                                   inputmode="numeric" autocomplete="one-time-code">
                        </div>
                        <div class="col-auto">
                            <button type="button" class="btn btn-primary" id="confirmTwoFactor">Confirm</button>
                            <button type="button" class="btn btn-outline-secondary" id="disableTwoFactor">Cancel</button>
                        </div>
                    </div>
                    @include('settings.partials.recovery-codes', ['recoveryCodes' => $recoveryCodes])
                @else
                    <p class="text-body-secondary">
                        Two-factor authentication is on: signing in requires a code from your
                        authenticator app.
                    </p>
                    @if ($passwordConfirmed)
                        @include('settings.partials.recovery-codes', ['recoveryCodes' => $recoveryCodes])
                        <button type="button" class="btn btn-outline-secondary" id="regenerateRecoveryCodes">
                            Regenerate recovery codes
                        </button>
                    @else
                        <button type="button" class="btn btn-outline-secondary" id="showRecoveryCodes">
                            Show recovery codes
                        </button>
                    @endif
                    <button type="button" class="btn btn-outline-danger" id="disableTwoFactor">
                        Disable two-factor authentication
                    </button>
                @endif
            </div>
        </div>

        <div class="card mb-4">
            <div class="card-header">Passkeys</div>
            <div class="card-body">
                @error('passkey')
                    <div class="alert alert-danger">{{ $message }}</div>
                @enderror
                <div class="alert alert-danger d-none" id="passkeyAddError"></div>

                <p class="text-body-secondary">
                    Sign in with your device's screen lock, fingerprint, or a hardware key —
                    no password to type or phish.
                </p>

                @if ($passkeys->isNotEmpty())
                    <ul class="list-group list-group-flush mb-3">
                        @foreach ($passkeys as $passkey)
                            <li class="list-group-item d-flex flex-wrap justify-content-between align-items-center gap-2 px-0">
                                <div>
                                    <div>{{ $passkey->name }}</div>
                                    <div class="small text-body-secondary">
                                        Added {{ App\Support\UserClock::local($passkey->created_at)->toFormattedDateString() }}
                                    </div>
                                </div>
                                <form method="post" data-passkey-remove
                                      action="{{ route('passkey.destroy', $passkey) }}">
                                    @csrf
                                    @method('DELETE')
                                    <button type="submit" class="btn btn-outline-danger btn-sm">Remove</button>
                                </form>
                            </li>
                        @endforeach
                    </ul>
                @endif

                <div class="row g-2 align-items-end d-none" id="passkeyAddRow">
                    <div class="col-auto">
                        <label for="passkeyAlias" class="form-label">Name (optional)</label>
                        <input type="text" class="form-control" id="passkeyAlias"
                               maxlength="60" placeholder="e.g. Work laptop">
                    </div>
                    <div class="col-auto">
                        <button type="button" class="btn btn-primary" id="addPasskey">Add a passkey</button>
                    </div>
                </div>
                <p class="small text-body-secondary d-none mb-0" id="passkeyUnsupported">
                    Passkeys need a secure connection (https, or localhost) and a browser that
                    supports WebAuthn — neither applies here, so passkeys can't be added from
                    this device right now.
                </p>
            </div>
        </div>

        <div class="card mb-4">
            <div class="card-header">Linked accounts</div>
            <div class="card-body">
                @error('social')
                    <div class="alert alert-danger">{{ $message }}</div>
                @enderror

                @forelse ($socialIdentities as $identity)
                    <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-2">
                        <div class="text-break">
                            <span class="fw-semibold">{{ ucfirst($identity->provider) }}</span>
                            <span class="text-body-secondary">— {{ $identity->email }}</span>
                        </div>
                        <form method="post" action="{{ route('settings.security.social.unlink', $identity) }}">
                            @csrf
                            @method('DELETE')
                            <button type="submit" class="btn btn-outline-danger btn-sm">Unlink</button>
                        </form>
                    </div>
                @empty
                    <p class="text-body-secondary">No linked sign-in providers.</p>
                @endforelse

                @if (config('services.google.client_id') && $socialIdentities->where('provider', 'google')->isEmpty())
                    <a href="{{ route('social.redirect', 'google') }}" class="btn btn-outline-secondary">
                        Link Google account
                    </a>
                @endif
            </div>
        </div>

        {{-- The client API's revoke list (App\Services\ConnectedApps). Shown while the
             API is on, and after it is switched off for as long as anything is still
             connected, so a token can always be taken back from the page that lists it.
             Named for apps *and* devices because a later MCP connection lands here
             beside the phone. --}}
        {{-- How to connect an assistant over MCP, while this install serves one. Only
             the address and the way in: an assistant's own screens are not described,
             since they change without us (the third-party rule in docs/help-rules.md). --}}
        @if (config('finuoso.mcp.enabled'))
            <div class="card mb-4" id="connect-assistant">
                <div class="card-header section-head">
                    <span>Connect an AI assistant</span>
                    <x-help-link key="connect-an-assistant" class="btn-sm p-0" />
                </div>
                <div class="card-body">
                    <p class="mb-2">
                        An assistant that supports remote MCP servers can read your Finuoso figures
                        with your permission. Add this address as a custom connector or MCP server
                        in the assistant's settings:
                    </p>
                    <input type="text" class="form-control font-monospace mb-3" readonly
                           value="{{ url('/mcp') }}" aria-label="MCP server address">
                    <p class="mb-2">For Claude Code, run:</p>
                    <input type="text" class="form-control font-monospace mb-3" readonly
                           value="claude mcp add --transport http finuoso {{ url('/mcp') }}" aria-label="Claude Code command">
                    <p class="small text-body-secondary mb-0">
                        You choose what it may see when you sign in from the assistant, and it can
                        only read: it cannot change anything or move money. It appears under
                        Connected apps and devices, where you can disconnect it at any time.
                    </p>
                </div>
            </div>
        @endif

        @if (config('finuoso.api.enabled') || config('finuoso.mcp.enabled') || $connectedApps->isNotEmpty())
            <div class="card mb-4" id="connected-apps">
                <div class="card-header">Connected apps and devices</div>
                <div class="card-body">
                    @forelse ($connectedApps as $app)
                        <div class="d-flex flex-wrap justify-content-between align-items-start gap-2 mb-3">
                            <div>
                                <div class="fw-semibold">{{ $app->client }}</div>
                                <div class="small text-body-secondary">
                                    Last checked in {{ $app->active_at->diffForHumans() }}
                                    @if (count($app->scopes) > 0)
                                        · can {{ implode('; ', array_map('lcfirst', $app->scopes)) }}
                                    @endif
                                </div>
                            </div>
                            <form method="post" action="{{ route('settings.security.connected-apps.destroy', $app->id) }}"
                                  data-confirm="Disconnect {{ $app->client }}? It will have to sign in again.">
                                @csrf
                                @method('DELETE')
                                <button type="submit" class="btn btn-outline-danger btn-sm">Disconnect</button>
                            </form>
                        </div>
                    @empty
                        <p class="text-body-secondary mb-0">No apps or devices are connected to your account.</p>
                    @endforelse
                </div>
            </div>
        @endif

        <div class="card mb-4">
            <div class="card-header">Sessions</div>
            <div class="card-body">
                @if (count($sessions) === 0)
                    <p class="text-body-secondary">No session information is available.</p>
                @else
                    <ul class="list-group list-group-flush mb-3">
                        @foreach ($sessions as $session)
                            <li class="list-group-item d-flex flex-wrap justify-content-between align-items-center gap-2 px-0">
                                <div>
                                    <div>{{ $session->device }}</div>
                                    <div class="small text-body-secondary">
                                        {{ $session->ip_address }} · last active {{ $session->last_active }}
                                    </div>
                                </div>
                                @if ($session->is_current)
                                    <span class="badge text-bg-primary">This device</span>
                                @endif
                            </li>
                        @endforeach
                    </ul>
                @endif

                <form method="post" action="{{ route('settings.security.other-sessions') }}"
                      data-confirm="{{ $signOutConfirm }}">
                    @csrf
                    @method('DELETE')
                    <button type="submit" class="btn btn-outline-danger">Sign out everywhere else</button>
                    <div class="form-text">
                        Ends every other session and "remember me" sign-in{{ $connectedApps->isNotEmpty() ? ', and disconnects your connected apps, which then have to be signed in again on each device' : '' }}.
                        You stay signed in here.
                    </div>
                </form>
            </div>
        </div>
    </x-settings-layout>

    {{-- Password confirmation modal: Fortify's sensitive endpoints require a
         freshly confirmed password; this collects it without leaving the page. --}}
    <div class="modal fade" id="confirmPasswordModal" tabindex="-1" aria-hidden="true">
        <div class="modal-dialog">
            <div class="modal-content">
                <div class="modal-header">
                    <h5 class="modal-title">Confirm your password</h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                </div>
                <form id="confirmPasswordForm">
                    <div class="modal-body">
                        <div class="alert alert-danger d-none" id="confirmPasswordError"></div>
                        <label for="confirmPasswordInput" class="form-label">Password</label>
                        <input type="password" class="form-control" id="confirmPasswordInput"
                               autocomplete="current-password" required>
                    </div>
                    <div class="modal-footer">
                        <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
                        <button type="submit" class="btn btn-primary">Confirm</button>
                    </div>
                </form>
            </div>
        </div>
    </div>
@endsection

@push('scripts')
<script type="module" @cspNonce>
    const modalEl = document.getElementById('confirmPasswordModal');
    const modal = window.bootstrap.Modal.getOrCreateInstance(modalEl);
    let pendingAction = null;

    function showError(el, message) {
        el.textContent = message;
        el.classList.remove('d-none');
    }

    async function withConfirmedPassword(action) {
        const status = await apiFetch('{{ route('password.confirmation') }}');
        if (status.confirmed) {
            await action();
            return;
        }
        pendingAction = action;
        document.getElementById('confirmPasswordError').classList.add('d-none');
        document.getElementById('confirmPasswordInput').value = '';
        modal.show();
    }

    modalEl.addEventListener('shown.bs.modal', () => {
        document.getElementById('confirmPasswordInput').focus();
    });

    document.getElementById('confirmPasswordForm').addEventListener('submit', async (event) => {
        event.preventDefault();
        try {
            await apiFetch('{{ route('password.confirm') }}', {
                method: 'POST',
                body: { password: document.getElementById('confirmPasswordInput').value },
            });
        } catch {
            showError(document.getElementById('confirmPasswordError'), 'That password is incorrect.');
            return;
        }
        modal.hide();
        if (pendingAction) {
            const action = pendingAction;
            pendingAction = null;
            await action();
        }
    });

    const errorEl = document.getElementById('twoFactorError');
    const reload = () => window.location.reload();

    const actions = {
        enableTwoFactor: () => withConfirmedPassword(async () => {
            await apiFetch('{{ url('/user/two-factor-authentication') }}', { method: 'POST' });
            reload();
        }),
        resumeTwoFactor: () => withConfirmedPassword(reload),
        showRecoveryCodes: () => withConfirmedPassword(reload),
        confirmTwoFactor: () => withConfirmedPassword(async () => {
            try {
                await apiFetch('{{ url('/user/confirmed-two-factor-authentication') }}', {
                    method: 'POST',
                    body: { code: document.getElementById('twoFactorCode').value.trim() },
                });
                reload();
            } catch {
                showError(errorEl, 'That code was not valid. Enter a fresh code from your authenticator app.');
            }
        }),
        regenerateRecoveryCodes: () => withConfirmedPassword(async () => {
            await apiFetch('{{ url('/user/two-factor-recovery-codes') }}', { method: 'POST' });
            reload();
        }),
        disableTwoFactor: () => withConfirmedPassword(async () => {
            await apiFetch('{{ url('/user/two-factor-authentication') }}', { method: 'DELETE' });
            reload();
        }),
    };

    for (const [id, handler] of Object.entries(actions)) {
        // disableTwoFactor appears in two states; bind every occurrence
        document.querySelectorAll(`#${id}`).forEach((el) => el.addEventListener('click', handler));
    }

    // --- Passkeys ---
    // Adding or removing a passkey needs a recently-proved strong factor
    // (App\Http\Middleware\RequiresRecentAuthentication), which a plain sign-in
    // does not stamp. For an account with a password that means the same
    // confirmation modal the 2FA actions use. An account without one cannot
    // satisfy that modal at all — but its only way in (Google or a passkey) does
    // stamp the mark on sign-in, so it is already fresh and goes straight through.
    const canConfirmPassword = @json(auth()->user()->password !== null);
    const withFreshFactor = (action) =>
        canConfirmPassword ? withConfirmedPassword(action) : action();

    if (window.passkeys.supported()) {
        document.getElementById('passkeyAddRow').classList.remove('d-none');

        document.getElementById('addPasskey').addEventListener('click', () => {
            const addError = document.getElementById('passkeyAddError');
            addError.classList.add('d-none');

            return withFreshFactor(async () => {
                try {
                    await window.passkeys.register(document.getElementById('passkeyAlias').value.trim() || null);
                    reload();
                } catch {
                    showError(addError, 'Adding the passkey failed or was canceled.');
                }
            });
        });
    } else {
        document.getElementById('passkeyUnsupported').classList.remove('d-none');
    }

    // The remove buttons are plain forms so they work without JS reaching them;
    // intercept to confirm first, then let the original submit through.
    document.querySelectorAll('form[data-passkey-remove]').forEach((form) => {
        form.addEventListener('submit', (event) => {
            if (form.dataset.confirmed) {
                return;
            }
            event.preventDefault();
            withFreshFactor(async () => {
                form.dataset.confirmed = '1';
                form.submit();
            });
        });
    });
</script>
@endpush
