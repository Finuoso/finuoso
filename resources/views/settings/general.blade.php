@extends('layouts.app')

@section('title', 'Finuoso: Settings — General')

@section('content')
    <x-settings-layout title="General">
        @php
            $hasLinks = $linkedGoals->isNotEmpty() || $linkedLineItems->isNotEmpty() || $linkedDebts->isNotEmpty() || $linkedRetirementAccounts->isNotEmpty();

            // One phrase per non-zero count, shared by the note and the modal.
            $ledgerPhrases = collect([
                'accounts' => 'account',
                'transactions' => 'transaction',
                'rules' => 'payee rule',
                'widgets' => 'dashboard widget',
            ])->filter(fn ($noun, $key) => $ledgerData[$key] > 0)
              ->map(fn ($noun, $key) => \Illuminate\Support\Number::format($ledgerData[$key]).' '.Str::plural($noun, $ledgerData[$key]));
            $ledgerSummary = $ledgerPhrases->join(', ', ' and ');
        @endphp

        <div id="generalSettingsForm">
            <div class="card mb-4">
                <div class="card-header">Starting page</div>
                <div class="card-body">
                    <p class="text-body-secondary">
                        Where you land after signing in, and when you click the logo.
                    </p>

                    <div class="row">
                        <div class="col-sm-6">
                            <label for="landing_page" class="form-label">Open this page first</label>
                            <select name="landing_page" id="landing_page" class="form-select">
                                @foreach ($landingPages as $key => $page)
                                    <option value="{{ $key }}" @selected($settings->landing_page === $key)>
                                        {{ $page['label'] }}
                                    </option>
                                @endforeach
                            </select>
                        </div>
                    </div>
                </div>
            </div>

            <div class="card mb-4">
                <div class="card-header">Timezone</div>
                <div class="card-body">
                    <p class="text-body-secondary">
                        Decides when your day, month and year turn over, and the day shown beside
                        anything Finuoso records. Set from your browser the first time you sign in.
                    </p>

                    <div class="row">
                        <div class="col-sm-6">
                            <label for="timezone" class="form-label">Your timezone</label>
                            <select name="timezone" id="timezone" class="form-select">
                                @foreach ($timezones as $region => $zones)
                                    <optgroup label="{{ $region }}">
                                        @foreach ($zones as $zone => $place)
                                            <option value="{{ $zone }}" @selected($timezone === $zone)>{{ $place }}</option>
                                        @endforeach
                                    </optgroup>
                                @endforeach
                            </select>
                        </div>
                    </div>
                </div>
            </div>

            <div class="card mb-4">
                <div class="card-header">Wording</div>
                <div class="card-body">
                    <p class="text-body-secondary">
                        What to call the two sides of your budget. The choice applies everywhere
                        the sections are named — the budget planner, the tracking worksheet, the
                        budget report, every category picker, and CSV exports.
                    </p>

                    @foreach ($cashFlowTerms as $terms)
                        <div class="form-check mb-2">
                            <input class="form-check-input" type="radio" name="cash_flow_terms"
                                   value="{{ $terms->value }}" id="cash_flow_terms_{{ $terms->value }}"
                                   @checked($settings->cash_flow_terms === $terms)>
                            <label class="form-check-label" for="cash_flow_terms_{{ $terms->value }}">
                                {{ $terms->label() }}
                                <span class="d-block small text-body-secondary">{{ $terms->description() }}</span>
                            </label>
                        </div>
                    @endforeach

                    <p class="small text-body-secondary mt-3 mb-0">
                        Transfers are called transfers either way.
                    </p>
                </div>
            </div>

            <div class="card mb-4">
                <div class="card-header">Suggestions</div>
                <div class="card-body">
                    <p class="text-body-secondary">
                        Finuoso can point out what is worth doing next — setting up a budget for
                        the new year, filling in last month's spending, or a category running well
                        over. Suggestions appear on your starting page and in the Next Steps
                        dashboard widget, and each one can be dismissed on its own.
                    </p>

                    {{-- The one App\Support\ViewPreference key that is not set from the
                         page it acts on, because it governs pages rather than belonging
                         to one. It therefore posts to the view-preference endpoint via
                         resources/js/view-prefs.js, not to this page's own form — which
                         is why it sits outside payload() in the script below. --}}
                    <div class="form-check form-switch">
                        <input class="form-check-input" type="checkbox" role="switch" value="1"
                               id="guidance_enabled" data-view-pref="guidance.enabled"
                               @checked($guidanceEnabled)>
                        <label class="form-check-label" for="guidance_enabled">
                            Show suggestions
                        </label>
                    </div>
                </div>
            </div>

            <div class="card mb-4">
                <div class="card-header">Email</div>
                <div class="card-body">
                    <p class="text-body-secondary">
                        When Finuoso is updated, we can send you a short summary of what changed in
                        that version — the same list Settings &rarr; About shows.
                    </p>

                    <div class="form-check form-switch">
                        <input class="form-check-input" type="checkbox" role="switch" value="1"
                               name="release_emails" id="release_emails"
                               @checked($settings->release_emails)>
                        <label class="form-check-label" for="release_emails">
                            Email me what's new in each release
                        </label>
                    </div>
                    {{-- Only where there is a bank feed to stop. The preference is kept
                         either way; with bank sync off there is nothing it could mean. --}}
                    @if (config('finuoso.bank_sync.enabled'))
                        <div class="form-check form-switch mt-2">
                            <input class="form-check-input" type="checkbox" role="switch" value="1"
                                   name="bank_emails" id="bank_emails"
                                   @checked($settings->bank_emails)>
                            <label class="form-check-label" for="bank_emails">
                                Email me when a bank connection stops syncing
                            </label>
                        </div>
                    @endif
                    {{-- Only where the operator has the digest on, the bank_emails reasoning. --}}
                    @if (config('finuoso.digest.enabled'))
                        <div class="form-check form-switch mt-2">
                            <input class="form-check-input" type="checkbox" role="switch" value="1"
                                   name="digest_emails" id="digest_emails" aria-describedby="digestEmailsHelp"
                                   @checked($settings->digest_emails)>
                            <label class="form-check-label" for="digest_emails">
                                Email me what is waiting when I have not used Finuoso for {{ config('finuoso.digest.quiet_days') }} days
                            </label>
                            <div id="digestEmailsHelp" class="form-text">
                                A short list of the suggestions and reminders you would have seen here.
                                Nothing is sent while you are signing in or using the phone app.
                            </div>
                        </div>
                    @endif
                </div>
            </div>

            <div class="card mb-4">
                <div class="card-header">Accounts and transactions</div>
                <div class="card-body">
                    <p class="text-body-secondary">
                        Budgeting and spend tracking work on their own, without linking bank
                        accounts. Turning this off hides the account ledger, its CSV import, and
                        the dashboard widgets that read from it. Turning it off deletes nothing —
                        your accounts and transactions come straight back if you turn it on again.
                        Once it is off, you can delete what is stored here if you no longer need it.
                    </p>

                    <div class="form-check form-switch">
                        <input class="form-check-input" type="checkbox" role="switch" value="1"
                               name="accounts_enabled" id="accounts_enabled"
                               @checked($settings->accounts_enabled)
                               @if ($hasLinks) data-has-links="1" @endif>
                        <label class="form-check-label" for="accounts_enabled">
                            Use accounts and transactions
                        </label>
                    </div>

                    @if ($hasLinks)
                        @php $linkCount = $linkedGoals->count() + $linkedLineItems->count() + $linkedDebts->count() + $linkedRetirementAccounts->count(); @endphp
                        <p class="small text-body-secondary mt-3 mb-0">
                            {{ $linkCount }} {{ Str::plural('item', $linkCount) }} elsewhere in the app
                            {{ $linkCount === 1 ? 'currently takes its' : 'currently take their' }}
                            value from an account. Turning accounts off asks you to release those
                            links first.
                        </p>
                    @endif

                    @if ($hasLedgerData)
                        <div class="d-flex flex-wrap align-items-center justify-content-between gap-2 mt-3 pt-3 border-top">
                            <p class="small text-body-secondary mb-0">
                                Still stored: {{ $ledgerSummary }}.
                            </p>
                            <button type="button" class="btn btn-outline-danger btn-sm"
                                    data-bs-toggle="modal" data-bs-target="#deleteLedgerDataModal">
                                Delete stored data
                            </button>
                        </div>
                    @endif
                </div>
            </div>
        </div>
    </x-settings-layout>

    @if ($hasLinks)
        {{-- Rendered up front rather than fetched, so flipping the switch can name the
             affected rows without a round trip. --}}
        <div class="modal fade" id="releaseLinksModal" tabindex="-1" aria-hidden="true">
            <div class="modal-dialog modal-dialog-scrollable">
                <div class="modal-content">
                    <div class="modal-header">
                        <h5 class="modal-title">Release account links?</h5>
                        <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                    </div>
                    <div class="modal-body">
                        <p>
                            These take their value from an account today. Turning accounts off
                            freezes each one at its current figure and switches it to a number
                            you enter by hand — you can edit them any time afterwards.
                        </p>

                        @if ($linkedGoals->isNotEmpty())
                            <h6 class="small text-uppercase text-body-secondary">Savings goals</h6>
                            <ul class="list-group list-group-flush mb-3">
                                @foreach ($linkedGoals as $goal)
                                    <li class="list-group-item d-flex justify-content-between">
                                        <span>{{ $goal->name }}</span>
                                        <span class="text-body-secondary">
                                            freezes at <x-money :amount="max(0, $goal->currentAmount())" />
                                        </span>
                                    </li>
                                @endforeach
                            </ul>
                        @endif

                        @if ($linkedLineItems->isNotEmpty())
                            <h6 class="small text-uppercase text-body-secondary">Life insurance items</h6>
                            <ul class="list-group list-group-flush mb-3">
                                @foreach ($linkedLineItems as $item)
                                    <li class="list-group-item">{{ $item->name }}</li>
                                @endforeach
                            </ul>
                        @endif

                        @if ($linkedDebts->isNotEmpty())
                            <h6 class="small text-uppercase text-body-secondary">Debts</h6>
                            <ul class="list-group list-group-flush mb-3">
                                @foreach ($linkedDebts as $debt)
                                    <li class="list-group-item d-flex justify-content-between">
                                        <span>{{ $debt->name }}</span>
                                        <span class="text-body-secondary">
                                            freezes at <x-money :amount="$debt->account->owedBalance()" />
                                        </span>
                                    </li>
                                @endforeach
                            </ul>
                        @endif

                        @if ($linkedRetirementAccounts->isNotEmpty())
                            <h6 class="small text-uppercase text-body-secondary">Retirement accounts</h6>
                            <ul class="list-group list-group-flush mb-0">
                                @foreach ($linkedRetirementAccounts as $retirementAccount)
                                    <li class="list-group-item d-flex justify-content-between">
                                        <span>{{ $retirementAccount->name }}</span>
                                        <span class="text-body-secondary">
                                            freezes at <x-money :amount="$retirementAccount->account->heldBalance()" />
                                        </span>
                                    </li>
                                @endforeach
                            </ul>
                        @endif
                    </div>
                    <div class="modal-footer">
                        <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
                        <button type="button" class="btn btn-danger" id="confirmReleaseLinks">
                            Release links and turn off accounts
                        </button>
                    </div>
                </div>
            </div>
        </div>
    @endif

    @if ($hasLedgerData)
        {{-- Counts rendered up front: nothing can add to them while the ledger is
             off, so there is no live figure to fetch. --}}
        <div class="modal fade" id="deleteLedgerDataModal" tabindex="-1" aria-labelledby="deleteLedgerDataTitle" aria-hidden="true">
            <div class="modal-dialog modal-dialog-centered">
                <div class="modal-content">
                    <div class="modal-header">
                        <h5 class="modal-title" id="deleteLedgerDataTitle">Delete your accounts and transactions?</h5>
                        <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                    </div>
                    <div class="modal-body">
                        <p>This permanently deletes:</p>
                        <ul class="mb-3">
                            @foreach ($ledgerPhrases as $phrase)
                                <li>{{ $phrase }}</li>
                            @endforeach
                            <li>saved import layouts and any CSV files waiting to be imported</li>
                        </ul>
                        <p class="text-body-secondary mb-0">
                            Your budgets, tracking worksheet, savings goals and debts are not
                            touched. There is no undo.
                        </p>
                        <div class="alert alert-danger d-none mt-3" id="deleteLedgerDataError" role="alert"></div>
                    </div>
                    <div class="modal-footer">
                        <button type="button" class="btn btn-secondary me-auto" data-bs-dismiss="modal">Cancel</button>
                        <button type="button" class="btn btn-danger" id="confirmDeleteLedgerData">Delete</button>
                    </div>
                </div>
            </div>
        </div>
    @endif
@endsection

@push('scripts')
<script type="module" @cspNonce>
    const indicator = window.createAutosaveIndicator();
    const url = '{{ route('settings.general.update') }}';
    const toggle = document.getElementById('accounts_enabled');
    const modalEl = document.getElementById('releaseLinksModal');

    function payload(extra = {}) {
        return {
            landing_page: document.getElementById('landing_page').value,
            accounts_enabled: toggle.checked,
            release_emails: document.getElementById('release_emails').checked,
            // Absent while bank sync is off, and then not sent: the endpoint
            // leaves a key it is not given alone.
            ...(document.getElementById('bank_emails') ? { bank_emails: document.getElementById('bank_emails').checked } : {}),
            ...(document.getElementById('digest_emails') ? { digest_emails: document.getElementById('digest_emails').checked } : {}),
            cash_flow_terms: document.querySelector('input[name="cash_flow_terms"]:checked').value,
            ...extra,
        };
    }

    // The navbar's Accounts entry is server-rendered from this preference, so changing
    // it leaves the menu stale until something re-renders the page: the entry lingers
    // after turning accounts off, and its routes answer 404 (EnsureAccountsEnabled).
    // A bare reload() re-renders the navbar and restores the scroll position, the same
    // idiom modal-form.js takes for a save that stays on the same document.
    //
    // A failed save never reloads, so a switch left where the user put it would sit
    // contradicting the server; `revert` puts it back to what is still stored.
    function save(extra = {}, { reload = false, revert = null } = {}) {
        indicator.begin();
        window.apiFetch(url, { method: 'PUT', body: payload(extra) })
            .then(() => {
                indicator.end();

                if (reload) {
                    window.location.reload();
                }
            })
            .catch(() => {
                indicator.end({ failed: true });
                revert?.();
            });
    }

    // Both toggle paths ask to store the opposite of what is stored now, so undoing a
    // failed save is the same move either way.
    const revertToggle = () => { toggle.checked = ! toggle.checked; };

    document.getElementById('landing_page').addEventListener('change', () => save());

    // Sent only by its own change, never in payload(): until a zone is kept the
    // picker shows the server's, and saving another field must not pin that.
    const timezone = document.getElementById('timezone');
    timezone.addEventListener('change', () => save({ timezone: timezone.value }));

    // An ordinary autosaving field, unlike accounts_enabled below: nothing
    // server-rendered reads it, so there is nothing to reload. It still reverts on a
    // failed save, or the switch would sit contradicting what is stored.
    const releaseEmails = document.getElementById('release_emails');
    releaseEmails.addEventListener('change', () => {
        save({}, { revert: () => { releaseEmails.checked = ! releaseEmails.checked; } });
    });
    const bankEmails = document.getElementById('bank_emails');
    bankEmails?.addEventListener('change', () => {
        save({}, { revert: () => { bankEmails.checked = ! bankEmails.checked; } });
    });
    const digestEmails = document.getElementById('digest_emails');
    digestEmails?.addEventListener('change', () => {
        save({}, { revert: () => { digestEmails.checked = ! digestEmails.checked; } });
    });
    document.querySelectorAll('input[name="cash_flow_terms"]').forEach((input) => {
        input.addEventListener('change', () => save());
    });

    // Only turning accounts *off* while links exist needs the confirmation; every
    // other change saves right away.
    if (modalEl && toggle?.dataset.hasLinks) {
        const modal = bootstrap.Modal.getOrCreateInstance(modalEl);
        let releasing = false;

        toggle.addEventListener('change', () => {
            if (toggle.checked) {
                save({}, { reload: true, revert: revertToggle });
                return;
            }

            modal.show();
        });

        document.getElementById('confirmReleaseLinks').addEventListener('click', () => {
            releasing = true;
            modal.hide();
            save({ release_links: true }, { reload: true, revert: revertToggle });
        });

        // Dismissing the modal cancels the intent and the switch goes back on;
        // confirming it does not, so the flag has to distinguish the two. Without it
        // hidden.bs.modal fires after the confirm too and flips the switch back on
        // while the server has already stored it off.
        modalEl.addEventListener('hidden.bs.modal', () => {
            if (! releasing && ! toggle.checked) {
                toggle.checked = true;
            }
        });
    } else {
        toggle.addEventListener('change', () => save({}, { reload: true, revert: revertToggle }));
    }

    // Deleting stored ledger data. The button opens the modal through Bootstrap's
    // own data attributes, so only the confirm needs a listener. A success
    // reloads — the note, the button and this modal all stop rendering once
    // nothing is left — and releases the scroll lock first, or the reload comes
    // back at the top of the page (the modal scroll-lock rule).
    const confirmDelete = document.getElementById('confirmDeleteLedgerData');

    if (confirmDelete) {
        const deleteError = document.getElementById('deleteLedgerDataError');

        confirmDelete.addEventListener('click', () => {
            confirmDelete.disabled = true;
            deleteError.classList.add('d-none');

            window.apiFetch('{{ route('settings.general.ledger-data.destroy') }}', { method: 'DELETE' })
                .then(() => {
                    window.releaseModalScrollLock();
                    window.location.reload();
                })
                .catch((err) => {
                    deleteError.textContent = err.status >= 400 && err.status < 500
                        ? err.message
                        : 'Nothing was deleted. The server could not complete the request.';
                    deleteError.classList.remove('d-none');
                    confirmDelete.disabled = false;
                });
        });
    }
</script>
@endpush
