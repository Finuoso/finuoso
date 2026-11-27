<x-mail::message>
# Someone is working on an account

@if ($reason === 'lockout')
Sign-in on **{{ $appName }}** hit the login throttle and locked out. That is the
rate limiter's own verdict, not a guess — enough wrong passwords arrived in a
minute to trip it.
@else
**{{ $attempts }}** failed sign-ins reached **{{ $appName }}** from one address
within {{ $windowMinutes }} minutes.
@endif

- **Source address:** {{ $ip }}
- **Account tried:** {{ $email ?? 'not recorded' }}
- **At:** {{ $occurredAt }}

If that address and account are yours, nothing is wrong — a password manager
filling a stale entry looks exactly like this.

Check what else that address has been doing, and whether fail2ban has already
dealt with it:

```
fail2ban-client status finuoso-auth
grep '{{ $ip }}' storage/logs/auth.log | tail -50
```

A **Login** line for that account after the failures is the one thing here worth
acting on immediately: it means the guessing stopped because it worked. Sign the
account's other sessions out from Settings → Security, and reset its password.

Further alerts about this address are suppressed for {{ $cooldownMinutes }} minutes,
so treat this as the start of something rather than the whole of it.

Thanks,<br>
Finuoso
</x-mail::message>
