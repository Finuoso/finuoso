{{--
    Two lines below use a ternary inside {{ }} where an inline @ i f / @ e n d i f
    would read more naturally, and both are deliberate. Blade only compiles a
    directive at a non-word boundary, so `... a day@endif` is left as literal
    text and the @ i f above it is never closed — the page 500s with "expecting
    endif" pointing at the end of the file. And `@endif (text)` is worse than
    that: the parenthesized part is taken as the directive's own expression and
    silently dropped, so the output is simply missing a word with nothing to
    show for it. A ternary has neither failure mode.
--}}
@php
    use App\Enums\AuthEventKind;
    use App\Support\Bytes;

    $login = AuthEventKind::Login;
    $distinct = AuthEventKind::DistinctLogin;
    $failed = AuthEventKind::FailedLogin;
    $attention = $report->limitsNeedingAttention();
    $backup = $report->backup;
@endphp
<x-mail::message>
# {{ $appName }} daily status

As of {{ $report->generatedAt->format('D j M Y, H:i') }} UTC.

@if ($report->schedulerLooksStalled())
**No recent daily snapshot.** Trends need `finuoso:status --snapshot` to run every day.
Check that the `scheduler` service is running on the host.

@endif
@if ($backup->headline() !== null)
**{{ $backup->headline() }}** {{ $backup->problem?->sentence() }}

@endif
@if ($report->keys?->headline() !== null)
**{{ $report->keys->headline() }}** {{ $report->keys->advice() }}

@endif
@if ($attention !== [])
## Needs attention

@foreach ($attention as $limit)
- **{{ $limit->name }}** — {{ $limit->formattedValue() }}{{ $limit->formattedCeiling() ? ' of '.$limit->formattedCeiling() : '' }} ({{ $limit->state()->label() }})
@endforeach

@else
Nothing is near a limit.

@endif
## People

| | Today | Last 7 days |
|:---|---:|---:|
| New users | {{ number_format($report->usersToday) }} | {{ number_format($report->users7) }} |
| People signing in | {{ number_format($report->count($distinct)) }} | {{ number_format($report->count7($distinct)) }} |
| Sign-ins | {{ number_format($report->count($login)) }} | {{ number_format($report->count7($login)) }} |
| Failed sign-ins | {{ number_format($report->count($failed)) }} | {{ number_format($report->count7($failed)) }} |

{{ number_format($report->usersTotal) }} users in total, {{ number_format($report->invitationsPending) }} invitation(s) outstanding,
{{ number_format($report->sessionsActive) }} session(s) active.

## Database

Total size **{{ Bytes::human($report->database->bytes) }}**{{ $report->bytesPerDay7 !== null ? ', growing '.Bytes::human(abs($report->bytesPerDay7)).' a day' : '' }}.
@if ($report->daysToBufferPool !== null)
At that rate it outgrows the InnoDB buffer pool in about {{ number_format($report->daysToBufferPool) }} days.
@endif

Queue: {{ number_format($report->jobsPending) }} waiting, {{ number_format($report->jobsFailed) }} failed.

## Backups

{{ $backup->isReported()
    ? 'Last successful dump **'.($backup->lastSuccessAt?->format('D j M Y, H:i') ?? '—').' UTC**'
        .($backup->dumpBytes !== null ? ', '.Bytes::human($backup->dumpBytes) : '')
        .', '.number_format($backup->localCopies ?? 0).' kept locally.'
    : $backup->problem?->sentence() }}
{{ $backup->offsiteEnabled
    ? 'Offsite copy last confirmed '.($backup->offsiteLastSuccessAt?->format('D j M Y, H:i') ?? 'never').' UTC.'
    : 'No offsite copy is configured.' }}
{{ $backup->verifyEnabled
    ? 'Last restore drill '.($backup->verifyLastSuccessAt?->format('D j M Y') ?? 'never').'.'
    : '' }}

<x-mail::button :url="$statusUrl">
Open the status page
</x-mail::button>

Running v{{ $report->build['version'] }} on {{ $report->build['environment'] }}.

Thanks,<br>
{{ $appName }}
</x-mail::message>
