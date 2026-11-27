<x-mail::message>
# A honey account was touched

Somebody used the address of a **{{ $appName }}** honey account: **{{ $trigger }}**.
That address exists nowhere outside the database. It isn't in the code, it has
never been mailed, and nobody has ever typed it. Whoever used it most likely got it
from a copy of the `users` table.

- **Account:** {{ $email }}
- **Source address:** {{ $ip ?? 'not recorded' }}
- **At:** {{ $occurredAt }}

This is not an attempt to be watched. **Treat it as a breach until you have
evidence that it isn't.** The one innocent explanation is that you used the address
yourself, while testing the tripwire for example.

Where the table could have come from:

- the live database (host root, `docker exec` into `mysql` or `backup`, leaked
  `DB_PASSWORD`);
- a backup archive, although every stored dump is `age`-encrypted and useless without
  the escrowed identity;
- an export or a hand-run dump taken outside the backup sidecar.

First steps:

```
docker compose exec app sh -c "grep -h 'Honey account touched' storage/logs/auth*.log"
fail2ban-client status finuoso-honey    # where that jail is installed
last -20; journalctl _COMM=sshd --since -7d | grep Accepted
```

Run the first line from the directory you deploy from.

Then rotate `DB_PASSWORD` and `DB_ROOT_PASSWORD`, and re-escrow them. Whether
`APP_KEY` has to go too depends on whether `.env` left the host (the canary token in
it tells you). Read what depends on that key in the hosting operator's runbook before rotating
it. Then check the hosting operator's tripwire notes for what else should have fired.

Further mail about this address is suppressed for a while. The auth log and the
fail2ban ban are not.

Thanks,<br>
Finuoso
</x-mail::message>
