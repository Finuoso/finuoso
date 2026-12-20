# Operator status reporting

How this installation is doing, as opposed to how anybody's money is doing.

Two surfaces over one report: an admin-only page at **`/settings/status`** and
**`php artisan finuoso:status`**, which also records the daily snapshot and mails the operator
digest. Both read `App\Services\StatusReporter`, so the page, the console and the email can never
quote different numbers. The report is cached under `StatusReporter::CACHE_VERSION`: **a new
property on `StatusReport` bumps it**, or a cached report of the old shape is read back.

**Read this before adding a metric, changing what is counted, or touching `auth_event_counts`.**
Several rules below record an implementation that was tried and is wrong.

## The counts-never-rows rule

`auth_event_counts` stores `(on_date, kind, total)` and **nothing else**: no `user_id`, no email,
no address. `AuthEventCountTest` pins the absent columns, so adding one has to be a deliberate act.

This is *less* personal data than the platform already keeps. `storage/logs/auth.log` records
`user_id`, `email` and `ip` for every login for 90 days, and the `sessions` table holds `user_id`,
`ip_address` and `user_agent` for every live session. The operator's questions (how many users,
how many signed up today, how many signed in) need none of that, so they are answered from a
structure that could not supply it.

The property it protects: **no admin surface reads another user's financial data.** Every query in
`StatusReporter` is a count, a sum or a max, and none selects a user row; `SystemStatusTest` pins
that a user's name and email do not appear on this page. Exactly one admin surface,
`/settings/users`, reads another user's identity and account state, because an operator lever over
an account cannot be built without naming it. That surface is bounded by
`App\Support\AdminUserRow::COLUMNS`, an allowlist whose docblock says what may never join it: any
column of the domain tables or any aggregate of one, **including a bare count**, since a count of a
person's records is a fact about them and the slope to a sum and a balance has no natural stop.
`AdminSurfaceTest` reads that list literally. *Seeing that a user exists is the point; seeing what
they have is what this app has never allowed.* This page stays on the aggregate side of that line.

## Why not parse the auth log

The obvious approach, wrong in three ways, the first of them silent.

- **Dev and production write different filenames.** `config/logging.php` defaults the `auth`
  channel to `daily` (`auth-2026-09-12.log`), while a host running fail2ban sets
  `LOG_AUTH_DRIVER=single`, because fail2ban expands its `logpath` once at jail start and a daily
  rename leaves it watching a dead inode. A parser tested locally reports **zero** in production.
- **`copytruncate` drops lines by design.** The host logrotate stanza uses it because php-fpm holds
  the file open; anything written between the copy and the truncate is gone.
- **"Today" is ambiguous and the history ends.** `config/app.php` is UTC while logrotate runs on
  host local time, so a day spans two files at a moving seam, and after 90 rotations there is no
  history to trend against.

Speed was never the objection (the busiest day on disk is under 8 KB). Fidelity was.

## The stock/flow split

A **flow** happens and must be counted as it occurs; a **stock** is true at an instant and can be
measured whenever you like.

| | Where | Written by |
|---|---|---|
| Flow | `auth_event_counts` | `CountAuthEvent` → `AuthEventCounter`, as each event fires |
| Stock | `status_snapshots` | `finuoso:status --snapshot`, once a day |

A snapshot taken at 09:10 UTC **cannot** know how many people signed in yesterday, so sign-ins are
counted as they happen; user counts and database size can be measured later, so they are not. Do not
add a `logins` column to `status_snapshots`, and do not derive a stock from the counter table.

## People versus visits

`Login` counts visits. `DistinctLogin` counts people, incremented only on a user's *first* login of
the day. The guard is a cache key that expires at midnight and is never persisted:

```php
if (Cache::add('dau:'.hash('sha256', $id.'|'.$date.'|'.config('app.key')), true, $ttl)) {
    $counter->record(AuthEventKind::DistinctLogin);
}
```

`Cache::add` is an atomic test-and-set (as in `AlertOnAuthAnomaly`'s cooldown), so the first login
of the day wins. `Login − DistinctLogin` is repeat visits, which the page reports. The key is hashed
because `CACHE_STORE=database` in deployed environments, and an unhashed key would leave a readable
*"user 4 signed in today"* row in the database all day; the row expires either way, so the hash just
declines to write plaintext when that costs nothing.

**Not:** a per-user daily hash table. Hashing `user_id` is obfuscation, not anonymization: the input
space is a few dozen integers, brute-forced instantly by anyone holding the table and `.env`, which
sit on the same machine and in the same nightly dump. A rotated, never-persisted salt fixes the
cryptography, but the *table* is kept, a permanent per-user-per-day activity record.

**Known inaccuracy, stated**: a mid-day cache flush (a deploy) loses every marker, so that day
over-counts people. Bounded to one day and visible as a spike; the page and digest footnote it.
Every alternative retains identity. It follows that **true daily-active users is not available**,
only daily sign-ins: a week-long session is one login. Measuring actives would mean a per-user write
on ordinary requests, the same trade under another name. **Not:** `users.last_seen_on`.

## Two separate listeners over the same events

`LogAuthEvent` and `CountAuthEvent` both fire on `Login`/`Failed`/`Lockout`. The log is *the
record* (who, from where, kept 90 days, read by fail2ban) and the counter is *the metric*, a count of
nobody; keeping them apart is what lets one store identity and the other none.

All three auth listeners are registered **explicitly** in `AppServiceProvider`, not by discovery,
because each type-hints `object` to fan several event classes into one handler. The comment there
names them; `VerifyDatabaseHealth` and `AlertOnFailedJob` must stay *out* of it or they fire twice.

`CountAuthEvent` **never throws**. It runs inside authentication, so a telemetry bug would be a
sign-in bug. A failed write logs a warning and returns, `AlertOnFailedJob`'s discipline.

## The database reading

`DatabaseInspector` is driver-switched, and **the two paths are not peers**. MySQL is the path that
answers the question; SQLite exists so local work and the suite are possible.
`DatabaseHealth::hasEngineDetail()` tells them apart, and the page *says which it is looking at*
rather than rendering empty cards.

- **Every MySQL query works with `performance_schema` off**, which a small host runs to buy back
  ~200 MB on 2 GB. `information_schema`, `SHOW GLOBAL STATUS` and `SHOW VARIABLES` are unaffected; a
  P_S-dependent figure would silently reopen that trade.
- Row counts on MySQL are InnoDB's estimate: right for "is this table growing", wrong for anything
  exact.
- `SHOW VARIABLES` returns `innodb_buffer_pool_size` as configured (`256M`), so `Bytes::parse()`
  reads the suffix. A `(float)` cast reads 256 *bytes* and reports a healthy database 100,000% over
  its pool.

## What the limits are, and what they are not

`LimitWatch` pairs a figure with the ceiling it will eventually hit, chosen for what bites first on a
2 GB / 1 vCPU host, not for completeness:

- **Data + indexes vs the InnoDB buffer pool**: the first real limit; past it the working set stops
  fitting in memory.
- **Buffer pool hit rate**: the same limit, visible earlier. Cumulative since server start, so the
  page prints uptime beside it.
- **Peak connections**: `Max_used_connections` is a high-water mark and catches a spike a live
  reading misses.
- **`failed_jobs` and `jobs`**, and **`sessions` and `cache` rows**: database-backed; `cache` evicts
  lazily on read and `sessions` only by `'lottery' => [2, 100]`.

The **ceilings** live in `config/finuoso.php`, as facts about a deployment. The **thresholds** (75%
Watch, 90% Critical) are constants in `LimitWatch`, a property of how a person reads a bar. An
**inverted** watch measures headroom: a 99.4% hit rate against a 99% floor is comfortable, and the
raw ratio would paint every healthy cache red. A watch with **no ceiling** is a figure worth trending
and is always `Ok` with no bar.

**A missing reading is a banner, not a `LimitWatch`.** `LimitWatch::$value` is a non-nullable float,
and "never reported" has no honest number, so the backups and key checks below are banners and
`StatusReport::overallState()` (not `worstLimitState()`) is what the badge and the digest's subject
read.

**There is deliberately no days-until-disk-full figure**: host disk, memory and load are out of scope
(below), and the app container cannot see the database volume. A countdown built on a number this
process does not have would be a guess wearing a projection's clothes.

## The scheduler, and why the page checks on it

`compose.yaml` carries a `scheduler` service running `schedule:work` over `routes/console.php`.
**The compose file lives on the deploy host, not in the image**, so a release adding a scheduled task
does not bring the service with it: a host on an older compose file (including the legacy
`docker-compose.prod.yml`) has to be updated, or the task silently never runs. The failure mode is
*silence*, a series that stops.

So `StatusReport::schedulerLooksStalled()` exists and the page leads with it: the one surface that
would notice has to say so. It fires on a snapshot older than yesterday, not today, because the run
is at 09:10 UTC and before then the newest snapshot is legitimately yesterday's.

The digest flag is folded into the **command string** in `routes/console.php` rather than
`->when()`, which would skip the whole invocation; the snapshot is taken every day whether or not
anybody is mailed.

## Idempotency, and one cross-driver trap

`finuoso:status --snapshot` is safe to repeat (scheduler, operator, redeploy). `captured_on` is
unique and the command finds-then-fills, so a later run corrects the day: a snapshot is a
measurement, not an event.

The lookup uses **`whereDate`, not `updateOrCreate` on the raw date string.** Eloquent's `date` cast
writes through the connection's *datetime* format, so the column holds `2026-09-13 00:00:00` while
`toDateString()` gives `2026-09-13`. On SQLite those differ, the match fails, the insert runs and the
unique index throws; MySQL truncates to `DATE` and hides it. `whereDate` compiles to
`date(captured_on) = ?` on both, and CI's MySQL leg keeps it honest.

The same discipline governs `AuthEventCounter`'s upsert: the column is `total`, not `count`, because
the update clause is a bare `total + 1` and `count + 1` reads against the SQL function on one driver.
That statement runs on the login path, where a parse error is an outage.

## The digest is not queued

`StatusDigestMail` is not `ShouldQueue`, like `TestMail` but for a sharper reason: **it reports on
the queue.** A digest saying "37 failed jobs" that is itself in that backlog is the one mail that must
not be queued. A blank `ALERT_EMAIL` sends nothing rather than erroring, the convention every
operator-shaped feature here follows.

## The error-alert rule

`App\Listeners\AlertOnError` mails `ALERT_EMAIL` when a page breaks for someone, since every 500
went to `laravel.log` and nothing read it. It is a **report callback** in `bootstrap/app.php`, so it
sees only what the handler reports: a 404, a validation failure, a 419 or a refused sign-in never
reaches it. Its method is `report()`, not `handle()`, because listener discovery would register a
`handle(Throwable)` in `app/Listeners` against its type-hint.

- **One mail per spot per cooldown** (`ERROR_ALERT_COOLDOWN`, 60 minutes), keyed by class and the
  first frame in the app's own code, plus an hourly cap across spots (`ERROR_ALERT_MAX_PER_HOUR`, 6).
  The framework's frame is the same for every bug, so keying on it would fold different bugs into one.
- **Counted in the file cache**, not the default store, which is the database on a stock install and
  so fails in the one outage this must still report.
- **It never throws.** Nothing guards a report callback, so a throw would replace the error being
  reported. A failed send logs and returns. `ErrorAlertMail` is not queued, the digest's reason.
- **It carries no reader's data**: the route's pattern rather than its path (`/invite/{token}` holds
  a secret), a user id rather than an address, and a `QueryException` as its SQLSTATE and the
  statement with placeholders, since its message carries the bindings.
- **HTTP only.** A queued job's last attempt already mails through `AlertOnFailedJob`, and a console
  command's error is printed to whoever ran it.

## Two Blade traps this template hit

Neither raises a compile error at the mistake.

- **`... a day@endif` is not compiled.** Blade matches a directive only at a non-word boundary, so an
  `@endif` right after a letter stays literal text and the `@if` is never closed. The page dies with
  *"unexpected end of file, expecting endif"* at the last line, nowhere near the cause.
- **`@endif (some text)` silently swallows the text**, taken as the directive's own expression.

Both were rewritten as a ternary inside `{{ }}`. The view-compile lint in `docs/testing.md` catches
the first and **cannot** catch the second; only reading the rendered mail does.

## The backups panel is a reading, not a measurement

Everything else on the page is something the application looked up. The dump, its encryption, its
offsite copy and the restore drill happen in a sidecar with no PHP in it, and the panel renders one
read-only heartbeat file that container writes; its footnote says so. A declared backup that has
never reported is a banner (above). **Blank is the off switch**: a deployment without
`BACKUP_STATE_FILE` says nothing, because a permanent red banner about a sidecar never meant to exist
trains the reader to ignore banners. Full reasoning in `docs/backup-rules.md`.

## The bank sync panel watches a pivot

Connections are counted by provider × status (`StatusReport::$bankConnections`), drawn once any
exist: a stock, never a list (no label, institution or owner). Its job is a provider pivot (the
offered-and-served rule in `docs/bank-sync-rules.md`): the retiring provider's Active count is the
drain still to go, plus the users the operator kept on it, and a NeedsAttention count rising on one
provider is that provider failing. The badge marks the instance's **default**, not the only provider
offered, since a kept user is offered their own.

Status alone misses the commonest trouble: a lapsed subscription, a provider down or one bank wanting
a sign-in leaves a connection **Active** while every sync errors. So the panel also counts, per
provider, Active connections whose `failing_since` is over a day old (`StatusReport::$bankFailing`,
the **Erroring 1d+** column). `failing_since` is the attention-mail rule's own clock, so the column and
the owner's mail agree on what trouble is.

## The key check is a banner, like the backups

`StatusReport::$keys` (`App\Support\KeyHealth`, from `App\Services\KeyRingAudit`) says whether the
stored secrets (bank credentials, two-factor secrets and recovery codes: the list in
`App\Support\EncryptedColumns`) still open under the configured keys, so a wrong or rotated-away
`APP_KEY` is not first found by a failed sync or a two-factor code that stops verifying.

- It decrypts a **sample**, the newest `finuoso.status.key_sample` rows per column (25): a key change
  shows in the newest rows first, and the page loads on a shared vCPU. The full read is
  `finuoso:rotate-key`'s, which is the procedure it points to.
- It reports **counts only**; nothing decrypted leaves the service.
- **Critical** when any value opens under no configured key. **Watch** when values open only under a
  previous key (a rotation left half-done), when `APP_PREVIOUS_KEYS` holds something that is not a
  key, or when `PASSKEYS_USER_HANDLE_SECRET` falls back to `APP_KEY`, the one passkey fact that
  decides whether a rotation is survivable.
- It joins `overallState()`. A reading that throws is no reading (null), never a 500.

## Deliberately out of scope

- **Host metrics** (load, memory, disk free). Not designed out: load and memory are readable from
  `/proc` inside the container and disk-free is one `disk_free_space()` call; the host provider's
  monitoring covers them today. The backup sidecar *can* see the database volume, so a
  `disk_free_bytes` field in its heartbeat would quietly overturn the no-countdown paragraph above.
  If it is added, amend that paragraph on purpose; `ROADMAP.md` carries it.
- **Request/route analytics, APM, an error tracker.** ROADMAP allows only server-side aggregate
  counters in the `auth_event_counts` shape.
- **`users.last_seen_on`**: see people versus visits.

## External probing: the half that cannot live here

Nothing inside the host can say the host is down, and if the app is down the digest does not send.
Set up three external monitors:

1. **Uptime**: poll `https://your-domain/up` from an external monitor that alerts `ALERT_EMAIL`. `/up`
   proves nginx → php-fpm → Laravel → database, and sits outside the `throttle:web` limiter so it can
   be polled.
2. **TLS expiry**: check the domain (and its `www` name) daily and alert once under a quarter of the
   certificate's lifetime remains. On an HSTS-preloaded domain (every `.app` name is) a failed renewal
   is a total outage with no HTTP fallback. If the check is a scheduled job of your own, give it a
   heartbeat too, since a schedule can stop without anything failing.
3. **A dead-man's switch on the nightly backup** (Healthchecks.io): the sidecar pings it at the start
   of each run, on success and on failure. The Backups panel reports the same facts in more detail,
   and cannot report the one that matters most: that the host holding the backups is gone.
