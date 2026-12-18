@extends('layouts.app')

@section('title', 'Finuoso: System status')

@section('main-class', 'container-fluid container-cards')

@section('content')
    {{--
        The operator's page: how the platform is doing, not how anybody's money
        is doing. Admin-only, and deliberately outside the settings tab shell —
        x-settings-layout's tab array carries no gating, and teaching it some
        for one admin entry is more machinery than a sibling page costs. The
        invitations page made the same call. See docs/status-reporting.md.

        Every figure on this page is an aggregate. No name, no email and no
        user's row appears here, which is the property the hosting operator's hardening checklist states
        about this application rather than an accident of what was convenient.
    --}}
    <x-page-header title="System status"
                   lead="How this installation is doing. Figures are aggregates only." />

    @php
        $login = \App\Enums\AuthEventKind::Login;
        $distinct = \App\Enums\AuthEventKind::DistinctLogin;
        $failed = \App\Enums\AuthEventKind::FailedLogin;
        $backup = $report->backup;
        // overallState, not worstLimitState: a backup that is not being reported
        // produces no LimitWatch at all, so the badge would otherwise read OK on
        // the one morning it must not. See StatusReport::overallState().
        $worst = $report->overallState();
    @endphp

    <div class="d-flex flex-wrap align-items-center justify-content-between gap-2 mb-3">
        <div class="text-body-secondary small">
            As of {{ $report->generatedAt->format('D j M Y, H:i') }} UTC
            @if ($report->build['timezone'] !== 'UTC')
                <span class="text-warning">(app timezone is {{ $report->build['timezone'] }})</span>
            @endif
        </div>
        <span class="badge text-bg-{{ $worst->variant() }}">{{ $worst->label() }}</span>
    </div>

    @if ($report->schedulerLooksStalled())
        {{--
            The one warning this page owes itself. Production ran no scheduler at
            all until this feature needed one, and docker-compose.prod.yml is a
            host-side file — so a scheduler service that never reached the host
            simply never starts, and nothing anywhere says so. Silence is the
            documented failure mode (the hosting operator's hardening checklist), which is why the surface
            that would notice has to be the one that speaks up.
        --}}
        <div class="alert alert-warning">
            <strong>No recent daily snapshot.</strong>
            @if ($report->lastSnapshotOn)
                The last one was captured {{ $report->lastSnapshotOn->format('j M Y') }}.
            @else
                None has ever been captured.
            @endif
            Trends on this page need <code>finuoso:status --snapshot</code> to run daily.
            Check that the <code>scheduler</code> service is running on the host
            (<code>docker compose ps</code>) — see <code>the hosting operator's runbook</code>.
        </div>
    @endif

    @if ($backup->needsAttention())
        {{--
            The scheduler warning above, escalated. The backup sidecar is declared
            in that same host-side docker-compose.prod.yml, so it fails the same
            silent way — nothing anywhere says the dump stopped — and the cost of
            that silence is the data rather than a trend line.

            Danger when the dump itself is stale or unreported, warning when only
            the offsite copy, the restore drill, or one failed run is at issue.
            Every phrase below is a ternary inside a print rather than an inline
            conditional: docs/status-reporting.md records both Blade traps this
            template has already hit, and the second one is invisible to the
            compile lint.
        --}}
        <div class="alert alert-{{ $backup->state()->variant() }}">
            <strong>{{ $backup->headline() }}</strong>
            {{ $backup->problem?->sentence() }}
            {{ $backup->lastSuccessAt
                ? 'The last successful dump was '.$backup->lastSuccessAt->format('j M Y, H:i').' UTC.'
                : '' }}
            {{ $backup->runInProgress() ? 'A run started at '.$backup->lastAttemptAt->format('H:i').' UTC and has not reported back.' : '' }}
            @if ($backup->lastError)
                <div class="small mt-1 font-monospace">{{ $backup->lastError }}</div>
            @endif
        </div>
    @endif

    @if ($report->keys?->needsAttention())
        {{--
            The backup banner's shape, for the same reason: a stored secret no
            configured key can open is an absence rather than a bar nearing a
            ceiling, and the first anyone would otherwise hear of it is a sync
            that fails or a two-factor code that stops verifying. Counts only,
            from App\Services\KeyRingAudit's sample — never a row.
        --}}
        <div class="alert alert-{{ $report->keys->state()->variant() }}">
            <strong>{{ $report->keys->headline() }}</strong>
            {{ $report->keys->advice() }}
        </div>
    @endif

    @if ($report->build['debug'] && ! app()->environment('local', 'testing'))
        <div class="alert alert-danger">
            <strong>APP_DEBUG is on.</strong> Stack traces and configuration are being
            exposed to anyone who triggers an error. Set <code>APP_DEBUG=false</code> and redeploy.
        </div>
    @endif

    {{-- ------------------------------------------------------------------ --}}
    <h2 class="h5 mt-4 mb-3">At a glance</h2>

    <div class="row g-3 mb-2">
        <div class="col-6 col-lg-3">
            <div class="card h-100">
                <div class="card-body">
                    <div class="text-body-secondary small">Total users</div>
                    <div class="fs-3">{{ number_format($report->usersTotal) }}</div>
                    <div class="small text-body-secondary">
                        {{ number_format($report->invitationsPending) }} invitation{{ $report->invitationsPending === 1 ? '' : 's' }} outstanding
                    </div>
                </div>
            </div>
        </div>

        <div class="col-6 col-lg-3">
            <div class="card h-100">
                <div class="card-body">
                    <div class="text-body-secondary small">New today</div>
                    <div class="fs-3">{{ number_format($report->usersToday) }}</div>
                    <div class="small text-body-secondary">
                        {{ number_format($report->users7) }} this week ·
                        {{ number_format($report->users30) }} this month
                    </div>
                </div>
            </div>
        </div>

        <div class="col-6 col-lg-3">
            <div class="card h-100">
                <div class="card-body">
                    <div class="text-body-secondary small">Signed in today</div>
                    {{--
                        People over visits, because a visit count cannot tell ten
                        people signing in once from one person signing in ten
                        times — and the second is the figure that matters once
                        registration opens. Neither is derived from any stored
                        identity: see the counts-never-rows rule.
                    --}}
                    <div class="fs-3">
                        {{ number_format($report->count($distinct)) }}
                        <span class="fs-6 text-body-secondary">
                            {{ $report->count($distinct) === 1 ? 'person' : 'people' }}
                        </span>
                    </div>
                    <div class="small text-body-secondary">
                        {{ number_format($report->count($login)) }} sign-in{{ $report->count($login) === 1 ? '' : 's' }}
                        @if ($report->repeatLogins() > 0)
                            · {{ number_format($report->repeatLogins()) }} repeat
                        @endif
                    </div>
                    <div class="text-primary mt-1">
                        <x-sparkline :points="array_values($report->seriesFor($login))"
                                     label="Sign-ins over the last 30 days" />
                    </div>
                </div>
            </div>
        </div>

        <div class="col-6 col-lg-3">
            <div class="card h-100">
                <div class="card-body">
                    <div class="text-body-secondary small">Failed sign-ins today</div>
                    <div class="fs-3 {{ $report->count($failed) > 0 ? 'text-warning' : '' }}">
                        {{ number_format($report->count($failed)) }}
                    </div>
                    <div class="small text-body-secondary">
                        {{ number_format($report->sessionsActive) }} session{{ $report->sessionsActive === 1 ? '' : 's' }} active now
                    </div>
                    <div class="text-warning mt-1">
                        <x-sparkline :points="array_values($report->seriesFor($failed))"
                                     label="Failed sign-ins over the last 30 days" />
                    </div>
                </div>
            </div>
        </div>
    </div>

    <div class="card mb-4">
        <div class="card-header">Authentication, last 30 days</div>
        <div class="table-responsive">
            <table class="table table-sm align-middle mb-0">
                <thead>
                    <tr>
                        <th>Event</th>
                        <th class="text-end">Today</th>
                        <th class="text-end">7 days</th>
                        <th class="d-none d-sm-table-cell">Trend</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach (\App\Enums\AuthEventKind::cases() as $kind)
                        <tr>
                            <td>{{ $kind->label() }}</td>
                            <td class="text-end {{ $kind->isAdverse() && $report->count($kind) > 0 ? 'text-warning' : '' }}">
                                {{ number_format($report->count($kind)) }}
                            </td>
                            <td class="text-end">{{ number_format($report->count7($kind)) }}</td>
                            <td class="d-none d-sm-table-cell {{ $kind->isAdverse() ? 'text-warning' : 'text-primary' }}">
                                <x-sparkline :points="array_values($report->seriesFor($kind))"
                                             :label="$kind->label().' over the last 30 days'" />
                            </td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
        <div class="card-footer small text-body-secondary">
            Counted as each event happens, as totals per day. No user, address or session is recorded here —
            &ldquo;people signing in&rdquo; is a first-sign-in-today marker that expires at midnight and is never stored.
            A cache clear mid-day makes that day over-count.
        </div>
    </div>

    {{-- ------------------------------------------------------------------ --}}
    <h2 class="h5 mt-4 mb-3">Database</h2>

    <div class="row g-3 mb-3">
        <div class="col-md-4">
            <div class="card h-100">
                <div class="card-body">
                    <div class="text-body-secondary small">Total size</div>
                    <div class="fs-3">{{ \App\Support\Bytes::human($report->database->bytes) }}</div>
                    <div class="small text-body-secondary">
                        @if ($report->bytesPerDay7 !== null)
                            {{ \App\Support\Bytes::human(abs($report->bytesPerDay7)) }}/day over the last week
                        @elseif ($report->bytesPerDay30 !== null)
                            {{ \App\Support\Bytes::human(abs($report->bytesPerDay30)) }}/day over the last month
                        @else
                            Growth needs two daily snapshots
                        @endif
                    </div>
                </div>
            </div>
        </div>

        <div class="col-md-8">
            <div class="card h-100">
                <div class="card-body">
                    <div class="text-body-secondary small">Engine</div>
                    <div>{{ $report->build['database'] ?: 'unknown' }}</div>
                    @if ($report->database->hasEngineDetail())
                        <div class="small text-body-secondary mt-1">
                            @if ($report->daysToBufferPool !== null)
                                About {{ number_format($report->daysToBufferPool) }} days before the data
                                outgrows the buffer pool at the current rate.
                            @endif
                            @if ($report->database->slowQueries !== null)
                                {{ number_format($report->database->slowQueries) }} slow queries since startup.
                            @endif
                        </div>
                    @else
                        {{--
                            The SQLite path exists so local work and the test
                            suite are possible, not to be comprehensive. Saying
                            so beats rendering empty cards that read as a broken
                            feature.
                        --}}
                        <div class="small text-body-secondary mt-1">
                            Engine internals (buffer pool, connections, slow queries) are reported for MySQL only.
                            This connection is <code>{{ $report->database->driver }}</code>.
                        </div>
                    @endif
                    <div class="small text-body-secondary mt-1">
                        Host disk, memory and load are not measured here — see the Linode dashboard.
                    </div>
                </div>
            </div>
        </div>
    </div>

    <div class="card mb-4">
        <div class="card-header">Limits to watch</div>
        <div class="list-group list-group-flush">
            @foreach ($report->limits as $limit)
                @php $ratio = $limit->ratio(); @endphp
                <div class="list-group-item">
                    <div class="d-flex flex-wrap justify-content-between align-items-baseline gap-2">
                        <span>{{ $limit->name }}</span>
                        <span class="text-{{ $limit->state()->variant() }}">
                            {{ $limit->formattedValue() }}@if ($limit->formattedCeiling())
                                <span class="text-body-secondary"> / {{ $limit->formattedCeiling() }}</span>
                            @endif
                        </span>
                    </div>
                    @if ($ratio !== null)
                        <div class="progress mt-2" style="height: 4px;"
                             role="progressbar"
                             aria-label="{{ $limit->name }}"
                             aria-valuenow="{{ round($ratio * 100) }}" aria-valuemin="0" aria-valuemax="100">
                            <div class="progress-bar bg-{{ $limit->state()->variant() }}"
                                 style="width: {{ round($ratio * 100, 1) }}%"></div>
                        </div>
                    @endif
                    @if ($limit->note)
                        <div class="small text-body-secondary mt-1">{{ $limit->note }}</div>
                    @endif
                </div>
            @endforeach
        </div>
    </div>

    @if ($report->database->largestTables())
        <div class="card mb-4">
            <div class="card-header">Largest tables</div>
            <div class="table-responsive">
                <table class="table table-sm align-middle mb-0">
                    <thead>
                        <tr>
                            <th>Table</th>
                            <th class="text-end">Rows</th>
                            <th class="text-end">Size</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($report->database->largestTables() as $table)
                            <tr>
                                <td class="font-monospace">{{ $table['name'] }}</td>
                                <td class="text-end">{{ number_format($table['rows']) }}</td>
                                <td class="text-end">
                                    {{ $table['bytes'] > 0 ? \App\Support\Bytes::human($table['bytes']) : '—' }}
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
            <div class="card-footer small text-body-secondary">
                Row counts are the engine's own estimate on MySQL, not a scan.
            </div>
        </div>
    @endif

    {{-- ------------------------------------------------------------------ --}}
    <h2 class="h5 mt-4 mb-3">Backups</h2>

    <div class="row g-3 mb-2">
        <div class="col-md-4">
            <div class="card h-100">
                <div class="card-body">
                    <div class="text-body-secondary small">Last successful dump</div>
                    <div class="fs-5 text-{{ $backup->state()->variant() }}">
                        {{ $backup->lastSuccessAt?->format('j M Y, H:i') ?? '—' }}
                    </div>
                    <div class="small text-body-secondary">
                        {{ $backup->isReported()
                            ? ($backup->dumpBytes !== null ? \App\Support\Bytes::human($backup->dumpBytes) : '—')
                                .' · '.number_format($backup->localCopies ?? 0).' kept locally'
                                .($backup->localBytes ? ' ('.\App\Support\Bytes::human($backup->localBytes).')' : '')
                            : $backup->problem?->sentence() }}
                    </div>
                </div>
            </div>
        </div>

        <div class="col-md-4">
            <div class="card h-100">
                <div class="card-body">
                    <div class="text-body-secondary small">Offsite copy</div>
                    <div class="fs-5">
                        {{ $backup->offsiteEnabled
                            ? ($backup->offsiteLastSuccessAt?->format('j M Y, H:i') ?? '—')
                            : 'Not enabled' }}
                    </div>
                    <div class="small text-body-secondary">
                        {{ $backup->offsiteEnabled
                            ? number_format($backup->remoteCopies ?? 0).' copies at the remote'
                            : 'A local-only backup shares the fate of the host it sits on.' }}
                    </div>
                </div>
            </div>
        </div>

        <div class="col-md-4">
            <div class="card h-100">
                <div class="card-body">
                    <div class="text-body-secondary small">Restore drill</div>
                    <div class="fs-5">
                        {{ $backup->verifyEnabled
                            ? ($backup->verifyLastSuccessAt?->format('j M Y') ?? '—')
                            : 'Not enabled' }}
                    </div>
                    <div class="small text-body-secondary">
                        {{ $backup->verifyEnabled && $backup->verifyTables !== null
                            ? number_format($backup->verifyTables).' tables · '
                                .number_format($backup->verifyRowsSampled ?? 0).' rows restored'
                            : 'An untested backup is a hypothesis.' }}
                    </div>
                </div>
            </div>
        </div>
    </div>

    <div class="small text-body-secondary mb-4">
        Every figure here is what the backup container last wrote about itself. This
        application verifies no backup and can read nothing but that one file, which is
        mounted read-only — so nothing on this page can be written from the app.
    </div>

    @if ($report->bankConnections !== [])
        {{-- ------------------------------------------------------------------ --}}
        <h2 class="h5 mt-4 mb-3">Bank sync</h2>

        <div class="card mb-4">
            <div class="card-header">Connections by provider</div>
            <div class="table-responsive">
                <table class="table table-sm mb-0">
                    <thead>
                        <tr>
                            <th>Provider</th>
                            @foreach (\App\Enums\BankConnectionStatus::cases() as $status)
                                <th class="text-end">{{ $status->label() }}</th>
                            @endforeach
                            <th class="text-end" title="Active, but every sync for over a day has ended in an error">Erroring 1d+</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($report->bankConnections as $provider => $byStatus)
                            <tr>
                                <td>
                                    {{ $provider }}
                                    @if ($provider === config('finuoso.bank_sync.provider'))
                                        <span class="badge text-bg-secondary ms-1" title="New users connect through this one; a user the operator assigned another keeps theirs">default</span>
                                    @endif
                                </td>
                                @foreach (\App\Enums\BankConnectionStatus::cases() as $status)
                                    <td class="text-end {{ $status === \App\Enums\BankConnectionStatus::NeedsAttention && ($byStatus[$status->value] ?? 0) > 0 ? 'text-warning' : '' }}">
                                        {{ number_format($byStatus[$status->value] ?? 0) }}
                                    </td>
                                @endforeach
                                @php
                                    $erroring = $report->bankFailing[$provider] ?? 0;
                                @endphp
                                <td class="text-end {{ $erroring > 0 ? 'text-warning' : '' }}" data-bank-erroring="{{ $provider }}">{{ number_format($erroring) }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
            <div class="card-footer small text-body-secondary">
                Counts only. Active connections on a provider that is not offered are the drain still to go.
                Erroring counts Active connections whose syncs have failed for over a day; their owners
                are emailed after {{ config('finuoso.bank_sync.attention_mail_after_days') }} days.
            </div>
        </div>
    @endif

    {{-- ------------------------------------------------------------------ --}}
    <h2 class="h5 mt-4 mb-3">Queue and build</h2>

    <div class="row g-3 mb-5">
        <div class="col-md-6">
            <div class="card h-100">
                <div class="card-header">Queue</div>
                <ul class="list-group list-group-flush">
                    <li class="list-group-item d-flex justify-content-between">
                        <span>Waiting</span><span>{{ number_format($report->jobsPending) }}</span>
                    </li>
                    <li class="list-group-item d-flex justify-content-between">
                        <span>Failed</span>
                        <span class="{{ $report->jobsFailed > 0 ? 'text-warning' : '' }}">
                            {{ number_format($report->jobsFailed) }}
                        </span>
                    </li>
                    @if ($report->oldestFailedJob)
                        <li class="list-group-item d-flex justify-content-between">
                            <span>Oldest failure</span>
                            <span>{{ $report->oldestFailedJob->format('j M Y') }}</span>
                        </li>
                    @endif
                </ul>
            </div>
        </div>

        <div class="col-md-6">
            <div class="card h-100">
                <div class="card-header">Build</div>
                <ul class="list-group list-group-flush">
                    @foreach ([
                        'Version' => $report->build['version'],
                        'Environment' => $report->build['environment'],
                        'PHP' => $report->build['php'],
                        'Laravel' => $report->build['laravel'],
                        'Queue / cache / session' => $report->build['queue'].' · '.$report->build['cache'].' · '.$report->build['session'],
                        'Mailer' => $report->build['mailer'],
                        'Backups' => $backup->isConfigured() ? 'reported' : 'not reported',
                    ] as $label => $value)
                        <li class="list-group-item d-flex justify-content-between gap-3">
                            <span class="text-body-secondary">{{ $label }}</span>
                            <span class="text-end">{{ $value }}</span>
                        </li>
                    @endforeach
                </ul>
            </div>
        </div>
    </div>
@endsection
