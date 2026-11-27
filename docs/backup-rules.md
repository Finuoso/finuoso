# Backup rules

Why the backup path is shaped the way it is. The operator runbook — the B2 account, the keys,
the restore commands — is the hosting operator's runbook, and the one-time upgrade steps are the 0.2.0
section of `docs/upgrade-notes.md`; the stack's own reasoning is
the hosting operator's deployment notes; open items are the hosting operator's hardening checklist.

Read this before changing `docker/backup/`, the `backup` service in `compose.yaml`,
`App\Services\BackupInspector` or `App\Support\BackupHealth`. Every rule below records a
simpler-looking arrangement that is wrong, and three of them record bugs that were live in the
first draft of this work.

Before this, the whole thing was twelve lines: `mysqldump | gzip` into a local Docker volume
on a `sleep 86400` loop, with `dump_once || true` swallowing every failure. It was unencrypted,
local-disk only, unverified, and silent. `ROADMAP.md` called the silence "the loudest gap on
this list."

## SQLite mode

The sidecar is in `compose.yaml` and runs on every install, SQLite or MySQL, because the default
install is SQLite and a backup that is a README step is one nobody takes before the day they need
it. `DB_CONNECTION` picks the source exactly as it picks the application's database;
`compose.mysql.yaml` adds only the server and its own `/backups` volume. Everything after the copy
is taken — encryption, the offsite copy, the heartbeat, the timer, retention — is one path for
both. Five things differ, and each is a simpler arrangement that is wrong.

- **`sqlite3 .backup`, never a file copy.** The application runs the file in WAL mode, so recent
  commits live in the `-wal` file until a checkpoint, and a `cp` or `tar` of `database.sqlite`
  misses them. Measured twice under a live writer that held its connection open: thousands of rows
  existed only in the `-wal` file while `database.sqlite` itself was still the size it had been
  before the writer started, and `.backup` captured every one of them. `.backup` is SQLite's online backup API: one
  read transaction, one committed state, and the app keeps writing beside it. The README used to
  tell people to stop the app and tar the volume; that was correct, and it was a step.
- **The database volume is mounted read-write.** A WAL reader has to be able to create the
  `-shm` file, so a read-only mount fails with "unable to open database file" whenever nothing
  else holds the database open. The widening is bounded the same way root on MySQL is: this
  container already reads every row. `restore.sh` writes through the same mount, which is what
  lets a restore over the live file be one command.
- **The drill runs every night, not on `BACKUP_VERIFY_DAY`.** A SQLite restore *is* decompressing
  the file, so the drill is a scratch copy, `PRAGMA integrity_check`, and an exact row count —
  no second server, no root password, under a second for a household database. The weekly
  cadence exists for MySQL because its drill loads a second copy into the live server.
- **The empty-copy check asks SQLite, not `grep`.** A copy is a database file, so the check
  decompresses it and counts its tables. There are no privileges to lose, but the same check
  catches `DB_DATABASE` pointing at a fresh empty file, which would otherwise back up nothing
  perfectly every night.
- **A restore deletes the old `-wal` and `-shm` before it moves the new file in, and only after
  the new file has passed `integrity_check`.** SQLite replays a `-wal` it finds beside a
  database, so a stale one — which a stopped container leaves behind exactly as a crash does —
  would be applied to the restored file. Checking first means a corrupt artifact leaves the live
  file and its WAL untouched. The restored file takes the replaced file's owner and mode, because
  the script runs as root and php-fpm writes as `www-data`; and it is counted from the scratch
  copy *before* the move, never by opening the live path afterwards, since the copy keeps the WAL
  flag in its header and opening it as root would plant a root-made file beside a database the
  application is about to write.

**Unencrypted by default, and said so.** With `BACKUP_AGE_RECIPIENTS` unset the copies are kept
in plaintext and never replicated, which is the lesser-of-two-failures branch below ("Local
dumps are encrypted too" is the rule; this is the state before anyone has configured it). It is
not a quiet default, and it cannot rely on the failure machinery to say so — a run with no key
is a *success*, `consecutive_failures` stays zero, and "no key yet" is now the ordinary first
state of every install rather than a misconfiguration somebody chose. So the heartbeat carries an
explicit `encrypted` boolean (an additive key, so `schema` stays 1), and
`BackupHealth::keptUnencrypted()` turns an explicit `false` into a warning with its own
headline. Only `false` counts: an absent key is a sidecar older than it, and reading absence as
"unencrypted" would raise an alarm after every rollback about a backup that is perfectly
encrypted. `compose.yaml` declares `BACKUP_STATE_FILE` for the same reason — a sidecar that always
runs is a backup the page must always report — with a bare `-` default so an empty value in
`.env` is still the off switch.

## The asymmetric-key rule

Dumps are encrypted with **`age`, to a public key**, and the matching identity is never on the
host. `BACKUP_AGE_RECIPIENTS` holds recipients only; the container that writes the archive
cannot read it back.

This is the rule the rest of the design bends around, so it is worth saying what it buys. The
offsite copy exists for one scenario — **this host is gone, or this host is somebody else's**.
A symmetric scheme (`restic`, `rclone crypt`, `gpg -c`) needs its passphrase present to write a
snapshot, so a host compromise hands over not just tonight's dump but every dump ever taken.
With an asymmetric key, the worst an attacker with root on this box gets is the fourteen days
of archives on its own disk, which they could have taken out of `/var/lib/mysql` anyway.

`restic` was the obvious alternative and was rejected on that one point. Its dedup, retention
policy and `restic check` are all genuinely better tools than what is here — and dedup is worth
close to nothing at this database's size, retention is a bucket lifecycle rule instead, and
`check` verifies the repository rather than the restore. None of that is worth trading the
property above.

Consequence, accepted deliberately: **restoring after a bad migration now needs the identity
fetched from escrow.** That is a password-manager lookup during an incident. It is the price of
the paragraph above, and `docker/backup/restore.sh --identity` is the one command that needs it.

## The drill runs on the plaintext, and that is not a shortcut

A host that cannot decrypt its own archives cannot restore one to check it. The resolution is
the order of the pipeline, not an exception to the rule above:

```
mysqldump | gzip  >  $tmp            # plaintext, transient, inside the run
gzip -t $tmp                          # integrity
grep -qm1 'CREATE TABLE'              # see the empty-dump rule below
[drill day] restore $tmp -> scratch DB, count, DROP
age -r $RECIPIENTS < $tmp > $out.age  # the only artifact kept
rm -f $tmp
```

Everything **stored** is encrypted. Everything **verified** is verified before encryption,
inside the same process, from a file that never outlives the run. The drill therefore proves
what an automatic check can prove — that mysqldump's output loads into MySQL and carries the
tables it should — and nothing proves the escrowed identity decrypts the archive except a
person doing it. That is a runbook step in the hosting operator's runbook, done quarterly, not a cron job.

## Local dumps are encrypted too

An earlier draft kept the local copy in plaintext so a fast restore needed no key, and encrypted
only on the way out. It is a defensible position — a plaintext dump beside a plaintext
`/var/lib/mysql` gives an attacker nothing new — but it fails the hosting operator's hardening checklist Tier 1
sentence on its own terms ("a leaked backup file" is in its list of real access paths), and it
means the format that is restored in a drill is not the format that is restored in an emergency.
One artifact, one path, one command.

## Nothing prunes the remote

The B2 application key is created **without `deleteFiles`**. Retention offsite is a bucket
lifecycle rule — dailies 90 days, monthlies 24 months — and `backup.sh` never issues a delete
against the remote.

This is what stops a compromised host from destroying the offsite history outright, which is otherwise
the obvious second move after encrypting the live database. It also means the local
`find -mtime +14 -delete` and the remote's retention are configured in two different places on
purpose; do not "fix" that by giving the key delete rights.

The monthly line exists because a corruption noticed in March must still be recoverable from
January, and ninety dailies do not reach that far.

### What withholding `deleteFiles` does not stop

It stops a *hard* delete, and that is all it stops. B2's hide call needs only `writeFiles`,
and so does uploading a new version over an existing name, so a key scoped exactly as above
can still hide every archive in the bucket or bury each one under garbage. rclone's own
`deletefile` does precisely that against B2 unless `--b2-hard-delete` is passed. Neither
destroys anything immediately: the old versions are still in the bucket, hidden or superseded,
and can be restored from the B2 console. What decides whether they survive is the lifecycle
rule's **days from hiding to deleting**, because B2 treats a superseded version the same way
as a hidden one.

That number is therefore the real guarantee this section offers: how long an attacker's
hiding can go unnoticed before it becomes permanent. the hosting operator's runbook sets it to 30 days
per prefix and says why it must not be the bucket preset of 1. The hiding would be visible
sooner than that if the archives are hidden: `remote_copies` on the Backups panel counts only
current files, so it collapses to one the night after. Overwriting leaves the count unchanged. It is not alerted, though, and a panel nobody opens
does not help.

B2 **Object Lock** is the stronger answer. It refuses both hiding and overwriting until a
retention date, whatever key asks. It is not used today. The cost to weigh is that it turns
retention from a rule you can edit into a date nobody can shorten, including you. It is tracked
in the hosting operator's hardening checklist.

This is also why the acceptance test in `docs/upgrade-notes.md` tries the delete with
`--b2-hard-delete`. A plain `deletefile` succeeds with a correctly scoped key and proves nothing.

## The empty-dump rule

`mysqldump` exits **0** for a database it could reach but had no rights to read, producing a
well-formed file with a header and no tables. That file gzips, encrypts and uploads perfectly,
and is worth nothing. A privilege change would otherwise turn into fourteen days of
valid-looking empty backups, discovered on the day they are needed.

So a run checks its own output for at least one `CREATE TABLE` before keeping it, and the drill
independently refuses a restore that produced no tables. Both were written after a test run
produced a 449-byte "successful" backup.

The check (`dump_has_tables`) reads the **whole** dump with `grep -c`. Do not change it to
`grep -q`. `grep -q` stops at the first match, and that match is a few lines in. On any dump
bigger than a pipe buffer, that kills `gunzip` with SIGPIPE, and under `pipefail` the check then
reports that a full database has no tables. 0.2.0 shipped with `grep -q`, and production's first
run refused its own good dump. The 449-byte fixture had been too small to show the problem. The
self-test now carries a fixture large enough to.

## `set -e` is not a safety net in this script

Three of the first draft's bugs were the same bug. `with_lock` calls the run as
`"$@" || status=$?`, and **an `||` context disables `errexit` for the entire call tree** — so a
failed `age` fell through to a failed `mv` and then recorded a success. `if ! replicate` does
the same thing to `replicate`'s body, so a failed upload set an offsite-success timestamp.

Every step that must stop the run therefore says so explicitly: `|| return 1`, or an `if` whose
failure branch calls `fail`. `set -euo pipefail` stays at the top because it still catches the
straight-line cases, but nothing in this file may *depend* on it. The CI `shell` job runs
`shellcheck` for this reason, and `--self-test` covers the pure helpers.

`pipefail` specifically is load-bearing in two places and always has been: without it
`mysqldump | gzip` reports gzip's exit code, and a truncated dump is promoted to the artifact
that is kept.

## The timer is a wall clock, not a sleep

`sleep 86400` fires 24 hours after the container started, so every deploy moved the "nightly"
dump to whatever time the deploy happened. `routes/console.php` picks a time 40 minutes after it for the status
snapshot explicitly to dodge the nightly mysqldump — and was describing a time nothing actually
ran at.

`seconds_until "$BACKUP_AT"` sleeps to the next occurrence of a fixed UTC hour instead, so the
hour survives restarts, and the two jobs are genuinely 40 minutes apart.

## The heartbeat is a file, and why it is not a database row

The sidecar writes one small JSON file into a `backup-state` volume, mounted **read-write** in
`backup` and **read-only** in `app`, `queue` and `scheduler`.
`App\Services\BackupInspector` reads it; `App\Support\BackupHealth` is what the page, the digest
and the console all render.

A `backup_runs` table was the obvious alternative and is wrong twice over. The backup container
would have to write the application's schema, coupling a shell script to Laravel's migrations;
and the failure this most needs to report — *the database is unreachable* — is exactly when a
database row cannot be written.

Four details that each break the feature silently:

- **Mode `0644`.** The sidecar runs as root and php-fpm reads as `www-data`. A tighter mode
  reports a perfectly healthy backup as `Unreadable`, and it is the likeliest way this ships
  broken.
- **Written temp-then-`mv`.** The status page reads this on every load. A non-atomic rewrite
  hands a reader half a file once a night, at the hour nobody is watching.
- **Its own volume, not a corner of `storage-app`.** That volume holds users' staged CSV
  uploads, and mounting it into the backup container would widen that container's reach for no
  reason — besides nesting a mount inside one Laravel manages.
- **All three of `app`, `queue` and `scheduler` mount it.** The page reads it in `app`; the
  nightly `finuoso:status --snapshot --email` reads it in `scheduler`. Mounting only `app`
  gives a correct page and a digest that reports the backup missing every single night.

### `schema`, and why an unknown one is refused

The file carries a `schema` integer, and `BackupInspector` refuses one it does not know rather
than reading the fields it recognizes. The sidecar and the application share `IMAGE_TAG` and
roll back together, but the heartbeat lives in a volume and **outlives the sidecar that wrote
it**: a rolled-back application reads a file a newer sidecar left behind until the older
sidecar's next run overwrites it. Reading v2 fields as though they were v1 is how a confident
wrong figure reaches the page in that window. **Additive optional keys do not bump it; a key
whose meaning changes does.**

## Blank is the off switch

`BACKUP_STATE_FILE` empty means this deployment does not claim to back anything up, and every
surface says nothing at all. Dev, CI and a fresh clone land here.

This is the same shape as `ALERT_EMAIL`, `STATUS_DIGEST` and `ANNOUNCE_RELEASES`, and for the
same reason: a permanent red banner about a sidecar that was never meant to exist teaches the
reader to ignore banners, which costs more than the thing it reports. Setting it is this
deployment *declaring* that it backs up — after which silence is an error and is loud.

The residual gap is real and is worth knowing: a production host whose `.env` is never updated
reports nothing and says nothing, which is the exact failure class this feature exists to
catch. It is mitigated in two places rather than by changing the default — the runbook makes it
a step, and the Build card on `/settings/status` prints `Backups — not reported`
unconditionally, so the omission is visible on the page rather than absent from it.

## Two thresholds, and why neither is 24 hours

`BackupHealth::looksStalled()` fires at **48 hours**, not 24. The dump is daily at a fixed hour,
so a perfectly healthy reading taken shortly before tonight's run is already almost a day old;
a 24-hour ceiling fires every evening on a working system. It is the same cry-wolf
`StatusReport::schedulerLooksStalled()` avoids by testing against *yesterday* rather than today.
48 is exactly one missed night: one skipped dump is a thing that happened, two is a thing that
is happening.

`verifyLooksStalled()` fires at **9 days** and is keyed on the last *successful* drill, never on
`last_run_at`. A drill that ran and failed is strictly worse than one that did not run, so
reading `last_run_at` would report the failing case as the healthy one — the single reading a
restore drill exists to prevent.

The offsite check deliberately has **no ceiling of its own**: the upload happens inside the same
run as the dump, so it cannot have a cadence of its own, and a second setting would be two
numbers that have to be kept equal.

## No LimitWatch when there is no figure

`StatusReporter::limits()` emits the backup watch **only when a real age exists**.
`LimitWatch::$value` is a non-nullable float, and both ways of inventing one are wrong: zero is
the greenest possible reading for the worst possible state, and a sentinel is a fabricated
number the page would then print back at the reader.

The consequence is that `worstLimitState()` stays `Ok` on a host that reports no backup at all,
which is why `StatusReport::overallState()` exists and why `StatusDigestMail` reads *that* for
its subject line. The whole value of a daily mail is that the ordinary ones can be skimmed, and
a missing backup is the one thing that must never be skimmable.

This is the same structural split the scheduler check already uses: some failures are a bar
approaching a ceiling, and some are the absence of a reading altogether. `StatusReporterTest`
pins it, so that "fixing" the missing watch with a sentinel fails a test rather than passing
review.

## Three layers, and no `ALERT_EMAIL` listener

1. **Healthchecks.io** — immediate, external, and the only layer that survives this host being
   gone. `/start` before a run, a plain ping with the run log after a good one, `/fail` with the
   error otherwise.

   It hears whether the **dump** succeeded and nothing finer: `run_once` treats a failed upload
   or a failed drill as a completed run, so both arrive at Healthchecks as successes. That is
   deliberate (the local dump is still a backup, and a failure alert for it would teach the
   reader to ignore alerts), and it means an offsite outage reaches you through layers 2 and 3
   only, once the last good copy is 48 hours old.
2. **The daily operator digest** — severity-led, so a dead backup leads the subject line.
3. **`/settings/status`** — the detail, on demand, with the banner.

There is deliberately no `AlertOnBackupFailure` listener. `AlertOnFailedJob` and
`AlertOnAuthAnomaly` exist because they hang off an event that fires *inside* this PHP process;
a dump failure happens in a container with no PHP in it, so a "listener" would in fact be a
poller, and the poller already exists. the hosting operator's production env template also argues that `ALERT_EMAIL`
must be a mailbox this application does not serve, because the failure most likely to need
alerting is mail itself — and a backup alert mailed from the box that just failed to back up
meets the same objection. Nothing is gained that the digest does not already cover twelve hours
later at worst, and mail volume trains the reader to ignore it.

## The drill's database name is a guard, not a convention

the hosting operator's runbook used to carry the instruction to "read the command twice and never point it
at `$DB_DATABASE`." The drill runs unattended, so there is no reader: `drill_target()` refuses
when the computed name equals the live one, and `restore.sh` refuses `--into` the live database
unless `--yes-overwrite-live` is passed. The live database is a legitimate destination on the
worst day; it simply cannot be reached by a typo or by a variable that went empty.

## Rolling back takes the sidecar with it

Every service in the compose file reads one `IMAGE_TAG`, so deploying a tag older than 0.2.0
also brings back the sidecar that predates all of this: an unencrypted local dump, no upload,
no Healthchecks ping and no heartbeat. The rolled-back status page cannot say so, because it
predates the Backups panel. **Healthchecks is the detector**, and it fires when its period and
grace run out, about 25 hours later. This is the one case where the layer built for "this host
is gone" is also the only layer that notices anything, so do not pause the check around a
rollback.

A separate tag for the sidecar would avoid the regression, but it would cost more than it saves.
It would be a fourth thing that has to be kept in step on the host, and a rollback is an emergency path that
should be one command. The upgrade notes' rollback paragraph covers the one practical
consequence: restoring an `.age` archive needs a `restore.sh` from 0.2.0 or later, whatever the
host is running.

## Root on MySQL, and the narrower thing that was not done

The drill needs `CREATE` and `DROP DATABASE`, which the app user does not have, so the `backup`
service now carries `DB_ROOT_PASSWORD`. That is a real widening for a container that previously
held only the app credentials.

It is bounded — the container already dumps every row in the database, and each environment has
its own `mysql` service — and the narrower alternative is a dedicated MySQL user granted
`CREATE`/`DROP` on `<db>_drill` only. That needs a manual `GRANT` on an existing deployment,
because MySQL's init scripts run once on a fresh data directory, so it is tracked in
the hosting operator's hardening checklist rather than folded in here.

## What is deliberately not reported

**`disk_free_bytes`.** `docs/status-reporting.md` states the absence of a days-until-disk-full
figure as a decision, partly on the grounds that the app container cannot see the MySQL volume.
The backup sidecar can, so a field in this file would quietly overturn that paragraph. It may
well be worth having — but as an amendment to that rule, made on purpose, not as a key that
appears in a JSON blob. It is in `ROADMAP.md`.
