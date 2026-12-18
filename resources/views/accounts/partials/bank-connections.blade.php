{{-- The Bank connections card. Everything it decides is ConnectionsPanel's (which
     ledgers each feed may take, whether a connection is draining, when it may sync
     again), so this only prints, and offers nothing the server would refuse. Both
     flows are drawn: a Paste flow opens bankConnectModal, a Widget flow (none
     today; SimpleFIN is a Paste flow) is a button bank-widget.js opens the provider's own script from, with
     options ConnectionsPanel filled in — nonce included — and whose answer posts
     through bankWidgetForm. AccountController admits the widget's origins to this
     page's CSP alone. See docs/bank-sync-rules.md.

     Ships collapsed behind a Show/Hide toggle, the retirement situation card's
     blueprint: once every bank account feeds a ledger there is nothing here to do.
     It opens on its own when something is waiting (ConnectionsPanel's `expanded`:
     a failing connection, or a bank account no ledger takes yet), and bank-link.js
     opens it for a #bankConnections link, which is where the needs-attention nudge
     points. --}}
@php
    $offered = $bankSync['offered'];
    $offeredFlow = $offered?->connectFlow();
    $canConnect = $offeredFlow !== null;
    $connectWidget = $bankSync['connectWidget'];
    $expanded = $bankSync['expanded'];
    $moveTo = $bankSync['moveTo'];
@endphp
<div class="card mb-4" id="bankConnections">
    <div class="card-header section-head">
        <span>Bank connections <x-help-link key="bank-sync" collapse="sm" class="btn-sm p-0 ms-1" /></span>
        <div class="d-flex gap-2">
            @if ($connectWidget)
                <button type="button" class="btn btn-sm btn-primary" data-bank-widget
                        data-widget-provider="{{ $connectWidget['provider'] }}"
                        data-widget-script="{{ $connectWidget['script'] }}"
                        data-widget-options="{{ json_encode($connectWidget['options']) }}"
                        data-action="{{ route('bank-connections.store') }}"
                        data-consent="1"
                        data-consent-version="{{ $bankSync['consent']['version'] }}"
                        data-method="POST">Connect a bank</button>
            @elseif ($canConnect)
                <button type="button" class="btn btn-sm btn-primary" data-bs-toggle="modal" data-bs-target="#bankConnectModal"
                        data-mode="new"
                        data-consent="1"
                        data-consent-provider="{{ $offered->key() }}"
                        data-field="{{ $offeredFlow->consoleField }}"
                        data-label="{{ $offeredFlow->label }}"
                        data-steps="{{ json_encode($offeredFlow->steps) }}"
                        data-help-label="{{ $offeredFlow->helpLabel }}"
                        data-token-shape="{{ $offeredFlow->tokenShape }}"
                        data-help-url="{{ $offeredFlow->help }}">Connect a bank</button>
            @endif
            <button class="btn btn-sm btn-outline-secondary collapse-toggle{{ $expanded ? '' : ' collapsed' }}" type="button"
                    data-bs-toggle="collapse" data-bs-target="#bankConnectionsBody"
                    aria-expanded="{{ $expanded ? 'true' : 'false' }}" aria-controls="bankConnectionsBody">
                <span class="when-collapsed">Show</span>
                <span class="when-expanded">Hide</span>
            </button>
        </div>
    </div>
    <div class="card-body collapse{{ $expanded ? ' show' : '' }}" id="bankConnectionsBody">
        @if ($moveTo)
            {{-- Only for a user the operator kept on another provider (ProviderAssignment::moveTarget()).
                 One-way, so it asks first; there is no button back. --}}
            <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 border rounded p-3 mb-3" data-bank-move>
                <p class="small mb-0">
                    New banks on this server now connect through {{ $moveTo->label() }}. Yours connect through
                    {{ $offered->label() }}, and can stay there; move when you are ready to connect them again.
                </p>
                <button type="button" class="btn btn-sm btn-outline-primary" data-bs-toggle="modal" data-bs-target="#bankMoveModal">Move to {{ $moveTo->label() }}</button>
            </div>
        @endif
        @if ($bankSync['connections']->isEmpty())
            <p class="text-muted mb-0">
                @if ($canConnect)
                    Connect a bank through {{ $offered->label() }} and its transactions arrive in your ledgers on their own,
                    a few times a day. <strong>Connect a bank</strong> walks through it.
                    <x-help-link key="bank-sync" class="btn-sm p-0" />
                @else
                    Connecting a bank is not available on this server right now.
                @endif
            </p>
        @endif

        @foreach ($bankSync['connections'] as $connection)
            @php
                $flow = $connection->provider()->connectFlow();
                $next = $bankSync['nextSync'][$connection->id];
                $needsAttention = $connection->status === \App\Enums\BankConnectionStatus::NeedsAttention;
                $draining = $bankSync['draining'][$connection->id];
                $held = $bankSync['held'][$connection->id] ?? 0;
                $setup = $bankSync['setup'][$connection->id] ?? null;
            @endphp
            <div class="bank-connection border rounded p-3 {{ $loop->last ? '' : 'mb-3' }}" data-connection="{{ $connection->id }}">
                <div class="d-flex flex-wrap justify-content-between align-items-start gap-2">
                    <div>
                        <strong>{{ $connection->label ?? $connection->provider()->label() }}</strong>
                        <span class="text-muted small ms-1">{{ $connection->provider()->label() }}</span>
                        @if ($needsAttention)
                            <span class="badge text-bg-warning ms-1">Needs attention</span>
                        @endif
                        <div class="small text-muted">
                            @if ($connection->last_synced_at)
                                Last synced {{ $connection->last_synced_at->diffForHumans() }}
                            @else
                                Not synced yet
                            @endif
                        </div>
                    </div>
                    <div class="d-flex flex-wrap gap-1">
                        @if ($next !== null)
                            <form method="post" action="{{ route('bank-connections.sync', $connection) }}" class="d-inline">
                                @csrf
                                <button type="submit" class="btn btn-sm btn-outline-secondary"
                                        @disabled($next->isFuture())
                                        @if ($next->isFuture()) title="It can sync again {{ $next->diffForHumans() }}" @endif>Sync now</button>
                            </form>
                        @endif
                        @if ($repair = $bankSync['repairWidgets'][$connection->id] ?? null)
                            <button type="button" class="btn btn-sm btn-warning" data-bank-widget
                                    data-widget-provider="{{ $repair['provider'] }}"
                                    data-widget-script="{{ $repair['script'] }}"
                                    data-widget-options="{{ json_encode($repair['options']) }}"
                                    data-action="{{ route('bank-connections.update', $connection) }}"
                                    data-consent="{{ $bankSync['consent']['needed'][$connection->id] ? '1' : '' }}"
                                    data-consent-version="{{ $bankSync['consent']['version'] }}"
                                    data-method="PUT">Reconnect</button>
                        @elseif ($bankSync['reconnectable'][$connection->id])
                            <button type="button" class="btn btn-sm btn-warning"
                                    data-bs-toggle="modal" data-bs-target="#bankConnectModal"
                                    data-mode="reconnect"
                                    data-consent="{{ $bankSync['consent']['needed'][$connection->id] ? '1' : '' }}"
                                    data-consent-provider="{{ $connection->provider }}"
                                    data-id="{{ $connection->id }}"
                                    data-name="{{ $connection->label }}"
                                    data-field="{{ $flow->consoleField }}"
                                    data-label="{{ $flow->label }}"
                                    data-steps="{{ json_encode($flow->repairSteps) }}"
                                    data-help-label="{{ $flow->helpLabel }}"
                                    data-token-shape="{{ $flow->tokenShape }}"
                                    data-help-url="{{ $flow->help }}">Reconnect</button>
                        @endif
                        <button type="button" class="btn btn-sm btn-outline-danger"
                                data-bs-toggle="modal" data-bs-target="#bankDisconnectModal"
                                data-id="{{ $connection->id }}"
                                data-name="{{ $connection->label }}"
                                data-revocable="{{ $connection->provider()->capabilities()->revocable ? '1' : '' }}"
                                data-provider="{{ $connection->provider()->label() }}">Disconnect</button>
                    </div>
                </div>

                @if ($connection->last_error)
                    <p class="small mb-0 mt-2 {{ $needsAttention ? 'text-danger' : 'text-warning-emphasis' }}">{{ $connection->last_error }}</p>
                @endif
                @if ($draining)
                    <p class="small mb-0 mt-2">
                        {{ $connection->provider()->label() }} is being retired on this server. Connect your bank through
                        {{ $offered->label() }}, then pick each ledger below its new account; this connection keeps
                        syncing whatever is still linked to it until then.
                    </p>
                @endif
                @if ($held > 0)
                    <p class="small mb-0 mt-2">
                        {{ trans_choice(':count transaction was|:count transactions were', $held) }} held back as possible
                        duplicates of rows already in your ledger, and not written.
                        <a class="text-nowrap" href="{{ route('bank-review.index') }}">Review {{ $held === 1 ? 'it' : 'them' }}</a>
                    </p>
                @endif

                {{-- A fresh connection with several accounts: one form links them all
                     (ConnectionsPanel::setup(), BankConnectionController::linkAll()), and
                     the first sync runs on that save. The per-account rows wait behind
                     a disclosure for the cases this form leaves to them: choosing where
                     a feed starts, or taking a ledger from another feed. --}}
                @if ($setup)
                    <form method="post" action="{{ route('bank-connections.links', $connection) }}" class="mt-3 bank-setup-form" data-bank-setup>
                        @csrf @method('PUT')
                        <p class="mb-2">
                            <strong>Choose a ledger for each account.</strong>
                            <span class="text-muted small d-block">
                                A new ledger takes everything the bank has sent, back to {{ $connection->availableFrom()->format('M j, Y') }}.
                                For a ledger you already have, choose where the bank's transactions begin: the suggestion picks up where its own transactions leave off. Saving fetches the bank's transactions right away.
                            </span>
                        </p>
                        <div class="table-responsive">
                            <table class="table table-sm mb-2 align-middle">
                                <tbody>
                                    @foreach ($connection->remoteAccounts as $remote)
                                        {{-- Each row is its own Import from scope (bank-link.js
                                             wires one per data-setup-row), posting starts[id]. --}}
                                        @php
                                            $start = $bankSync['starts'][$remote->id];
                                            $setupKey = $setup[$remote->id]['default'] === '' ? 'none' : $setup[$remote->id]['default'];
                                        @endphp
                                        <tr data-setup-row>
                                            <td>
                                                {{ $remote->name }}
                                                @if ($remote->institution)
                                                    <div class="small text-muted">{{ $remote->institution }}</div>
                                                @endif
                                            </td>
                                            <td>
                                                <select name="links[{{ $remote->id }}]" class="form-select form-select-sm w-auto" aria-label="Ledger for {{ $remote->name }}" data-start-select>
                                                    <option value="" @selected($setup[$remote->id]['default'] === '')>Not now</option>
                                                    @foreach ($setup[$remote->id]['choices'] as $choice)
                                                        <option value="{{ $choice['id'] }}" @selected($setup[$remote->id]['default'] === (string) $choice['id'])>{{ $choice['name'] }}</option>
                                                    @endforeach
                                                    <option value="new" @selected($setup[$remote->id]['default'] === 'new')>+ Create a new ledger for this account</option>
                                                </select>
                                                <div class="mt-2" data-bank-start @if ($setupKey === 'none') hidden @endif>
                                                    <div data-start-choice data-start-key="{{ $setupKey }}">
                                                        @include('accounts.partials.bank-start-choice', ['choice' => $start['choices'][$setupKey] ?? $start['choices']['none'], 'field' => "starts[{$remote->id}]", 'idPrefix' => 'setupFrom'])
                                                    </div>
                                                    @foreach ($start['choices'] as $key => $choice)
                                                        <template data-start-for="{{ $key }}">
                                                            @include('accounts.partials.bank-start-choice', ['choice' => $choice, 'field' => "starts[{$remote->id}]", 'idPrefix' => 'setupFrom'])
                                                        </template>
                                                    @endforeach
                                                </div>
                                            </td>
                                        </tr>
                                    @endforeach
                                </tbody>
                            </table>
                        </div>
                        <button type="submit" class="btn btn-sm btn-primary">Save and fetch transactions</button>
                    </form>
                @endif

                @if ($connection->remoteAccounts->isNotEmpty())
                    @if ($setup)
                        <details class="mt-3">
                            <summary class="small text-muted">Link one account at a time, or choose where each one starts</summary>
                    @endif
                    <div class="table-responsive mt-2">
                        <table class="table table-sm mb-0 align-middle bank-feeds">
                            <thead>
                                <tr>
                                    <th>Bank account</th>
                                    <th>Linked account</th>
                                    <th>Status</th>
                                </tr>
                            </thead>
                            <tbody>
                                @foreach ($connection->remoteAccounts as $remote)
                                    <tr>
                                        <td>
                                            {{ $remote->name }}
                                            @if ($remote->institution)
                                                <div class="small text-muted">{{ $remote->institution }}</div>
                                            @endif
                                        </td>
                                        <td>
                                            {{-- Submitting asks the server what the change would do (preview URL) and,
                                                 when it touches a feed that is already linked, shows it in
                                                 bankLinkConfirmModal first; bank-link.js sets the three hidden
                                                 answers below. The server refuses an unconfirmed change anyway.
                                                 A linked feed shows its ledger with a Change link: re-pointing one
                                                 is rare, so the picker and Save wait behind it (is-editing). An
                                                 unlinked feed opens editing, since picking a ledger is the point. --}}
                                            <form method="post" action="{{ route('remote-accounts.link', $remote) }}"
                                                  class="bank-link-form @unless ($remote->account_id) is-editing @endunless"
                                                  data-preview-url="{{ route('remote-accounts.link.preview', $remote) }}"
                                                  data-remote-name="{{ $remote->name }}">
                                                @csrf @method('PUT')
                                                <input type="hidden" name="confirmed" value="" disabled>
                                                <input type="hidden" name="move" value="" disabled>
                                                <input type="hidden" name="reset" value="" disabled>
                                                @if ($remote->account_id)
                                                    <div class="small" data-link-summary>
                                                        {{ $remote->account?->name }}
                                                        <button type="button" class="btn btn-link btn-sm p-0 align-baseline" data-link-edit-open>Change</button>
                                                    </div>
                                                @endif
                                                {{-- A native select is as wide as its longest option, so the feed
                                                     holding a ledger is never part of the option's text: it filled
                                                     the table's width with one long name. Held ledgers are grouped
                                                     instead, and the one picked is named in the note below the
                                                     picker (bank-link.js). The confirm dialog still says what the
                                                     other feed loses. --}}
                                                @php
                                                    $held = collect($bankSync['ledgerChoices'][$remote->id])
                                                        ->filter(fn (array $c) => ($c['keptBy'] || $c['moving']) && $c['id'] !== $remote->account_id);
                                                    $free = collect($bankSync['ledgerChoices'][$remote->id])->diffKeys($held);
                                                @endphp
                                                <div class="d-flex flex-wrap align-items-center gap-1" data-link-edit>
                                                    <select name="account_id" class="form-select form-select-sm w-auto" aria-label="Ledger fed by {{ $remote->name }}">
                                                        <option value="">Not linked / Reset</option>
                                                        @if ($held->isEmpty())
                                                            @foreach ($free as $choice)
                                                                <option value="{{ $choice['id'] }}" @selected($choice['id'] === $remote->account_id)>{{ $choice['name'] }}</option>
                                                            @endforeach
                                                        @else
                                                            @if ($free->isNotEmpty())
                                                                <optgroup label="Available">
                                                                    @foreach ($free as $choice)
                                                                        <option value="{{ $choice['id'] }}" @selected($choice['id'] === $remote->account_id)>{{ $choice['name'] }}</option>
                                                                    @endforeach
                                                                </optgroup>
                                                            @endif
                                                            <optgroup label="Already fed">
                                                                @foreach ($held as $choice)
                                                                    <option value="{{ $choice['id'] }}"
                                                                            data-fed-note="{{ $choice['keptBy'] ? $choice['keptBy'].' feeds this ledger now. Saving takes it over.' : 'Linked to '.$choice['moving'].' now. Saving moves it here.' }}">{{ $choice['name'] }}</option>
                                                                @endforeach
                                                            </optgroup>
                                                        @endif
                                                        <option value="new">+ Create a new ledger for this account</option>
                                                    </select>
                                                    <button type="submit" class="btn btn-sm btn-outline-primary">Save</button>
                                                    @if ($remote->account_id)
                                                        <button type="button" class="btn btn-link btn-sm" data-link-edit-cancel>Cancel</button>
                                                    @endif
                                                    <div class="w-100 small text-muted" data-fed-note-box hidden></div>
                                                </div>
                                                {{-- Where the feed starts writing, shown only while editing: at rest
                                                     it only restated a start chosen once, and the Status column
                                                     says how the feed stands. The answer depends on the ledger
                                                     picked, so each choice's version waits in a template and
                                                     bank-link.js swaps it in. --}}
                                                @php
                                                    $startKey = $remote->account_id ?? 'none';
                                                    $start = $bankSync['starts'][$remote->id];
                                                @endphp
                                                <div class="mt-2" data-bank-start @if ($startKey === 'none') hidden @endif>
                                                    <div data-start-choice data-start-key="{{ $startKey }}">
                                                        @include('accounts.partials.bank-start-choice', ['choice' => $start['choices'][$startKey] ?? ['default' => [], 'options' => []]])
                                                    </div>
                                                    @foreach ($start['choices'] as $key => $choice)
                                                        <template data-start-for="{{ $key }}">
                                                            @include('accounts.partials.bank-start-choice', ['choice' => $choice])
                                                        </template>
                                                    @endforeach
                                                </div>
                                            </form>
                                        </td>
                                        <td>
                                            @php
                                                $status = $bankSync['feedStatus'][$remote->id];
                                            @endphp
                                            <span class="badge text-bg-{{ $status['tone'] }}">{{ $status['label'] }}</span>
                                            <div class="small {{ $status['stale'] ? 'text-warning-emphasis' : 'text-muted' }}">
                                                {{ $status['asOf'] !== null ? 'Bank data as of '.$status['asOf'] : 'No data from the bank yet' }}
                                            </div>
                                            @if ($status['warning'])
                                                <div class="small text-warning-emphasis">{{ $status['warning'] }}</div>
                                            @endif
                                            @if ($status['currency'])
                                                <div class="small text-warning-emphasis" data-feed-currency>{{ $status['currency'] }}</div>
                                            @endif
                                        </td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                    @if ($setup)
                        </details>
                    @endif
                @endif
            </div>
        @endforeach
    </div>
</div>

{{-- Connect and Reconnect share one form: the trigger's data attributes name the
     provider's own field and wording, since a draining connection's provider is not
     the one a new connection uses. --}}
<div class="modal fade" id="bankConnectModal" tabindex="-1" aria-hidden="true" data-bs-backdrop="static">
    <div class="modal-dialog modal-dialog-centered modal-dialog-scrollable">
        <form class="modal-content" method="post" data-modal-form id="bankConnectForm" action="{{ route('bank-connections.store') }}">
            @csrf
            <input type="hidden" name="_method" id="bankConnectMethod" value="POST">
            <input type="hidden" name="provider" id="bankConnectProvider" value="{{ $offered?->key() }}">
            <div class="modal-header">
                <h5 class="modal-title" id="bankConnectTitle">Connect a bank</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body">
                {{-- The agreement, first: what Finuoso receives and does with it, copied
                     from the provider's template below by the script, and a box the
                     server requires ticked (BankConsentTerms::ensureAccepted()). Hidden
                     and disabled, so not posted, on a Reconnect that already has an
                     agreement to today's wording on record. --}}
                <div class="mb-3" id="bankConsent" hidden>
                    <div class="border rounded p-2 bg-body-tertiary" id="bankConsentTerms"></div>
                    <div class="form-check mt-2">
                        <input class="form-check-input" type="checkbox" name="consent" value="{{ $bankSync['consent']['version'] }}"
                               id="bankConsentCheck" required disabled>
                        <label class="form-check-label" for="bankConsentCheck">I agree to let Finuoso receive and use my bank data as described above.</label>
                    </div>
                </div>
                {{-- The provider's own steps (ConnectFlow::$steps, or $repairSteps for a
                     Reconnect), filled by the script below from the trigger. Most people
                     have never heard of the service the token comes from, so the modal
                     says what to do there before it asks for anything. --}}
                <ol class="small ps-3" id="bankConnectSteps" hidden></ol>
                <p class="mb-3" id="bankConnectHelpLink" hidden></p>
                <label class="form-label fw-bold" for="bankConnectToken" id="bankConnectLabel">Setup token</label>
                <textarea class="form-control font-monospace" id="bankConnectToken" name="setup_token" rows="3"
                          required autocomplete="off" spellcheck="false" data-allow-digits></textarea>
                {{-- Filled by bank-token.js when a pasted token looks cut short or is
                     the wrong thing. A hint only: the form still submits. --}}
                <div class="form-text text-warning-emphasis" id="bankConnectCheck" role="status" hidden></div>
                <div class="form-text" id="bankConnectHelp">
                    Paste it here. It works once: Finuoso trades it for its own access, stored encrypted, and never shows it again.
                </div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
                <button type="submit" class="btn btn-primary" id="bankConnectSubmit">Connect</button>
            </div>
        </form>
    </div>
</div>

{{-- A widget's answer, posted as an ordinary form: bank-widget.js fills the action,
     the method and the answer as JSON beside the nonce the widget was opened with,
     then submits. The server spends the nonce and has the provider verify the
     answer against it before claiming anything. --}}
@if ($bankSync['widgetNonce'])
    <form method="post" id="bankWidgetForm" hidden>
        @csrf
        <input type="hidden" name="_method" value="POST">
        <input type="hidden" name="provider" value="{{ $offered?->key() }}">
        <input type="hidden" name="widget" value="">
        <input type="hidden" name="nonce" value="{{ $bankSync['widgetNonce'] }}">
        {{-- The agreed version, set by bank-widget.js once Agree and connect is pressed. --}}
        <input type="hidden" name="consent" value="">
    </form>

    {{-- A widget opens the provider's own window, so the agreement is asked here
         first, and the window opens only on Agree and connect (bank-widget.js). --}}
    <div class="modal fade" id="bankConsentModal" tabindex="-1" aria-hidden="true" aria-labelledby="bankConsentModalTitle">
        <div class="modal-dialog modal-dialog-centered modal-dialog-scrollable">
            <div class="modal-content">
                <div class="modal-header">
                    <h5 class="modal-title" id="bankConsentModalTitle">Before you connect</h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                </div>
                <div class="modal-body" id="bankConsentModalTerms"></div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
                    <button type="button" class="btn btn-primary" id="bankConsentAgree">Agree and connect</button>
                </div>
            </div>
        </div>
    </div>
@endif

{{-- The agreement's wording, one per provider the card can open. --}}
@foreach ($bankSync['consent']['terms'] as $consentProvider => $consentTerms)
    <template data-bank-consent-terms="{{ $consentProvider }}">
        @include('accounts.partials.bank-consent-terms', ['terms' => $consentTerms, 'version' => $bankSync['consent']['version']])
    </template>
@endforeach

{{-- The confirm for changing a feed that is already linked, or for resetting one.
     One dialog for the card: bank-link.js fills the title, the lines of impact, the
     optional answer and the duplicate warning from the server's preview, then posts
     the form it was opened for. A reset is its own button, never a checkbox, so it
     cannot ride along on a plain unlink unnoticed. --}}
<div class="modal fade" id="bankLinkConfirmModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content">
            <div class="modal-header">
                <h5 class="modal-title" data-link-title>Change this feed?</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body">
                <ul class="mb-3" data-link-lines></ul>
                <div class="form-check mb-0 d-none" data-link-move-field>
                    <input class="form-check-input" type="checkbox" id="bankLinkMove" data-link-move>
                    <label class="form-check-label" for="bankLinkMove" data-link-move-label></label>
                </div>
                <div class="alert alert-warning small mb-0 mt-3 d-none" data-link-warning></div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
                <button type="button" class="btn btn-outline-danger d-none" data-link-reset>Reset</button>
                <button type="button" class="btn btn-primary" data-link-confirm>Confirm change</button>
            </div>
        </div>
    </div>
</div>

<div class="modal fade" id="bankDisconnectModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content">
            <div class="modal-header">
                <h5 class="modal-title">Disconnect <span class="bankDisconnectName"></span>?</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body">
                <p>It stops syncing, its ledgers are released, and its access is deleted from Finuoso.
                    <span id="bankDisconnectRevoke"></span></p>
                <p class="mb-0">Transactions it already wrote stay in your ledgers. To connect again later you will need a new token.</p>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-secondary me-auto" data-bs-dismiss="modal">Cancel</button>
                <form class="d-inline" method="post" id="bankDisconnectForm">
                    @csrf @method('DELETE')
                    <button type="submit" class="btn btn-danger">Disconnect</button>
                </form>
            </div>
        </div>
    </div>
</div>

@if ($moveTo)
<div class="modal fade" id="bankMoveModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content">
            <div class="modal-header">
                <h5 class="modal-title">Move to {{ $moveTo->label() }}?</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body">
                <p>New bank connections will go through {{ $moveTo->label() }}. Your {{ $offered->label() }} connections
                    keep syncing while you connect each bank again and pick its ledger, and each ledger carries on from
                    the last transaction the old connection wrote.</p>
                <p class="mb-0">You cannot move back yourself once you have moved.</p>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-secondary me-auto" data-bs-dismiss="modal">Cancel</button>
                <form class="d-inline" method="post" action="{{ route('bank-provider.move') }}">
                    @csrf @method('PUT')
                    <button type="submit" class="btn btn-primary">Move</button>
                </form>
            </div>
        </div>
    </div>
</div>
@endif

@push('scripts')
<script type="module" @cspNonce>
document.getElementById('bankConnectModal').addEventListener('show.bs.modal', (e) => {
    const trigger = e.relatedTarget;
    const reconnect = trigger.dataset.mode === 'reconnect';
    const token = document.getElementById('bankConnectToken');
    document.getElementById('bankConnectTitle').textContent = reconnect ? `Reconnect ${trigger.dataset.name}` : 'Connect a bank';
    document.getElementById('bankConnectSubmit').textContent = reconnect ? 'Reconnect' : 'Connect';
    document.getElementById('bankConnectMethod').value = reconnect ? 'PUT' : 'POST';
    document.getElementById('bankConnectProvider').disabled = reconnect;
    document.getElementById('bankConnectForm').action = reconnect
        ? `/bank-connections/${trigger.dataset.id}`
        : '{{ route('bank-connections.store') }}';
    document.getElementById('bankConnectLabel').textContent = trigger.dataset.label;
    token.name = trigger.dataset.field;
    token.value = '';
    // What a token of this provider looks like, for bank-token.js; the change
    // event is how it hears the field was emptied and drops a stale hint.
    token.dataset.tokenShape = trigger.dataset.tokenShape || '';
    token.dispatchEvent(new Event('change'));
    // The agreement: shown and required when the trigger asks for it, else
    // hidden and disabled so nothing is posted for it.
    const asking = trigger.dataset.consent === '1';
    const terms = asking ? document.querySelector(`template[data-bank-consent-terms="${trigger.dataset.consentProvider}"]`) : null;
    document.getElementById('bankConsentTerms').replaceChildren(...(terms ? [terms.content.cloneNode(true)] : []));
    document.getElementById('bankConsent').hidden = !asking;
    const consentCheck = document.getElementById('bankConsentCheck');
    consentCheck.disabled = !asking;
    consentCheck.checked = false;
    // Built with textContent: the steps and the help URL are the adapter's, but
    // nothing here assembles markup from a string.
    const steps = document.getElementById('bankConnectSteps');
    let list = [];
    try { list = JSON.parse(trigger.dataset.steps || '[]'); } catch { list = []; }
    steps.replaceChildren(...list.map((text) => {
        const item = document.createElement('li');
        item.className = 'mb-1';
        item.textContent = text;
        return item;
    }));
    steps.hidden = list.length === 0;

    const holder = document.getElementById('bankConnectHelpLink');
    holder.replaceChildren();
    holder.hidden = !trigger.dataset.helpUrl;
    if (trigger.dataset.helpUrl) {
        const link = document.createElement('a');
        link.href = trigger.dataset.helpUrl;
        link.target = '_blank';
        link.rel = 'noopener noreferrer';
        link.className = 'btn btn-sm btn-outline-primary';
        link.textContent = trigger.dataset.helpLabel || 'Get one here';
        holder.append(link);
    }
});

document.getElementById('bankDisconnectModal').addEventListener('show.bs.modal', (e) => {
    const trigger = e.relatedTarget;
    document.querySelectorAll('#bankDisconnectModal .bankDisconnectName').forEach((el) => el.textContent = trigger.dataset.name);
    document.getElementById('bankDisconnectRevoke').textContent = trigger.dataset.revocable === '1'
        ? `${trigger.dataset.provider} is told to revoke it too.`
        : `${trigger.dataset.provider} has no way for Finuoso to revoke it, so revoke it there as well.`;
    document.getElementById('bankDisconnectForm').action = `/bank-connections/${trigger.dataset.id}`;
});
</script>
@endpush
