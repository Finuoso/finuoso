<x-mail::message>
# A page broke

Someone on **{{ $appName }}** ({{ $appUrl }}, version {{ $version }}) hit an error
the app did not handle, and was shown the error page.

- **Exception:** {{ $exceptionClass }}
- **Where:** {{ $where }}
- **Request:** {{ $request ?? 'none recorded' }}
- **User:** {{ $userId !== null ? '#'.$userId : 'not signed in' }}
- **At:** {{ $occurredAt }}

```
{{ $message }}
```

`storage/logs/laravel.log` on the host has the full message and stack trace.
Further errors at this spot are not mailed for {{ $cooldownMinutes }} minutes, and
the log still records every one.
</x-mail::message>
