<x-mail::message>
@if ($suspended)
# An account was suspended automatically

**{{ $email }}** kept hitting **{{ $appName }}**'s rate limits: {{ $reason }}.
A person using the app cannot do that, so the account has been suspended and
every session it had signed out.
@else
# An administrator account is being rate-limited

**{{ $email }}** kept hitting **{{ $appName }}**'s rate limits: {{ $reason }}.
Administrators are never suspended automatically, so nothing has been done —
this is yours to judge.
@endif

- **Account:** {{ $email }} (user {{ $userId }})
- **Addresses seen:** {{ $ips === [] ? 'none recorded' : implode(', ', $ips) }}
- **At:** {{ $occurredAt }}

Nothing the account holds has been touched.
@if ($suspended)
If this is a real person with a runaway browser tab, reinstate them from
Settings → People. They will need to sign in again.

The addresses above are banned at the firewall by the `finuoso-abuse` jail:
@else
If that is not you, suspend the account from the console
(`php artisan finuoso:suspend {{ $email }} --force`) and change its password.
@endif

```
fail2ban-client status finuoso-abuse
grep '"user_id":{{ $userId }}' storage/logs/auth.log | tail -50
```

Thanks,<br>
Finuoso
</x-mail::message>
