<x-mail::message>
# A queued job failed

`{{ $jobName }}` exhausted its retries on **{{ $appName }}** and has been moved to
`failed_jobs`. If it was an invitation or a password reset, the person waiting on it
received nothing.

- **Connection / queue:** {{ $connectionName }} / {{ $queueName }}
- **Failed at:** {{ $failedAt }}
- **Exception:** {{ $exceptionClass }}

```
{{ $exceptionMessage }}
```

Triage on the host, from the environment's own directory:

```
docker compose -f docker-compose.prod.yml exec app php artisan queue:failed
docker compose -f docker-compose.prod.yml ps queue
docker compose -f docker-compose.prod.yml exec app php artisan finuoso:mail-test you@example.com
```

`queue:retry <id>` re-queues the job once the cause is fixed.

Thanks,<br>
Finuoso
</x-mail::message>
