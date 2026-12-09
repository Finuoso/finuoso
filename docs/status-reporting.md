# Operator status reporting

How this installation is doing, as opposed to how anybody's money is doing.
Built 2026-09-12, ahead of opening the platform beyond invite-only.

Two surfaces over one report: an admin-only page at **`/settings/status`** and
**`php artisan finuoso:status`**, which also records the daily snapshot and mails
the operator digest. Both read `App\Services\StatusReporter`, so the page, the
console and the email can never quote different numbers.

**Read this before adding a metric, changing what is counted, or touching
`auth_event_counts`.** Several of the rules below record an implementation that
was tried and is wrong.

---

## The counts-never-rows rule

`auth_event_counts` stores `(on_date, kind, total)` and **nothing else**. It has
no `user_id`, no email, no address. `AuthEventCountTest` pins the absent columns,
and that test exists so that adding one has to be a deliberate act.

This is not caution for its own sake — it is *less* personal data than what the
platform already keeps. `storage/logs/auth.log` records `user_id`, `email` and
`ip` for every login and keeps it 90 days. The `sessions` table holds `user_id`,
`ip_address` and `user_agent` for every live session, and Security settings
already renders them. The operator's questions — how many users, how many
signed up today, how many signed in — need none of that, so they are answered
from a structure that could not supply it.

It also preserves a property the hosting operator's hardening checklist states deliberately, and the
property has since been **narrowed rather than kept whole** — which is worth
reading before adding anything here.

As written, it was: *there is no in-app admin role that can read another user's
data.* Every query in `StatusReporter` is still a count, a sum or a max, and none
selects a user row; `SystemStatusTest` pins that a user's name and email do not
appear on this page. Nothing below changes for this file.

What changed is that `/settings/users` landed in 2026-09-21, and an operator
lever over an account cannot be built without naming the account. So the honest
statement now is: **no admin surface reads another user's financial data**, and
exactly one reads their identity and account state. That narrowing lives in
`App\Support\AdminUserRow`, whose `COLUMNS` constant is the allowlist and whose
docblock says what may never join it — any column of the domain tables, any
aggregate of one, **including a bare count**, because a count of a person's
records is still a fact about them and the slope to a sum and then a balance has
no natural stopping place. `AdminSurfaceTest` reads that list literally and
renders the page against another user's fixture.

The distinction to hold on to is the one that made the departure acceptable:
*being able to see that a user exists is the point; being able to see what they
have is the thing this app has never allowed.* This page stays on the far side
of it — aggregates only — and that is the invariant to check when adding
anything here.

## Why not parse the auth log

It was the obvious approach and it is wrong in three ways, of which the first is
silent.

**Dev and production write different filenames.** `config/logging.php` defaults
the `auth` channel to `daily`, so dev has `auth-2026-09-12.log`.
the hosting operator's production env template sets `LOG_AUTH_DRIVER=single`, so production has one
`auth.log` — because fail2ban expands its `logpath` exactly once at jail start
and a daily rename would leave it watching a dead inode (the hosting operator's runbook).
A parser written and tested locally therefore reports **zero** on the deployed
host, which is the same works-here-does-nothing-there failure class that
the hosting operator's hardening checklist records for the scheduler.

**`copytruncate` drops lines by design.** The host logrotate stanza uses it
because php-fpm holds the file open; anything written between the copy and the
truncate is gone. Small, and not boundable.

**"Today" is ambiguous and the history ends.** `config/app.php` is hardcoded UTC
while logrotate runs on host local time, so a day spans `auth.log` plus part of
`auth.log.1` at a seam that moves. After 90 rotations there is no history left to
trend against.

Speed was never the objection: auth lines are ~110 bytes and the busiest day on
disk is under 8 KB. Fidelity was.

## The stock/flow split

A **flow** is something that happens and has to be counted as it occurs. A
**stock** is something true at an instant that can be measured whenever you like.

| | Where | Written by |
|---|---|---|
| Flow | `auth_event_counts` | `CountAuthEvent` → `AuthEventCounter`, as each event fires |
| Stock | `status_snapshots` | `finuoso:status --snapshot`, once a day |

Neither duplicates the other, and the reason is not tidiness: a snapshot taken at
09:10 UTC **cannot** retroactively know how many people signed in yesterday. Sign-ins
are not recoverable after the fact, which is why they are counted at the moment
they happen; user counts and database size are, which is why they are not.

So: don't add a `logins` column to `status_snapshots`, and don't try to derive a
stock from the counter table.

## People versus visits

`Login` counts visits. `DistinctLogin` counts people — incremented only on a
user's *first* login of the day.

The guard is a cache key that expires at midnight and is never persisted:

```php
if (Cache::add('dau:'.hash('sha256', $id.'|'.$date.'|'.config('app.key')), true, $ttl)) {
    $counter->record(AuthEventKind::DistinctLogin);
}
```

`Cache::add` is an atomic test-and-set — the same one `AlertOnAuthAnomaly` uses
for its per-address cooldown — so the first login of the day wins and every later
one is a no-op. `Login − DistinctLogin` is repeat visits, which the page reports
rather than leaving to the reader.

The key is hashed because `CACHE_STORE=database` in every deployed environment:
an unhashed key would put a readable *"user 4 signed in today"* row in MySQL for
the rest of the day. The hash is not load-bearing security — the row expires
either way — it simply declines to write the plaintext when that costs nothing.

**A per-user daily hash table was considered and rejected.** It is the obvious
alternative and it fails here. Hashing `user_id` is obfuscation rather than
anonymization: the input space is integers 1..N for a few dozen N, brute-forced
instantly by anyone holding both the table and `.env` — which on this host is the
same machine and the same nightly dump. A daily-rotated, never-persisted salt
does fix the cryptography, but the *table* is retained, so it would keep a
permanent per-user-per-day activity record — more personal data than the
`users.last_seen_on` column this feature already declines to add, with its
privacy resting on a secret that sits in the same MySQL instance all day.

**Known inaccuracy, stated rather than hidden**: a cache flush mid-day (a deploy
clearing cache) loses every marker, so that day over-counts people as they sign
in again. Bounded to one day, and visible as a spike rather than as silence. The
page and the digest both footnote it. Every alternative retains identity, which
is the trade this design exists to avoid.

It follows that **true daily-active users is not available**, only daily
sign-ins: somebody holding a live session for a week is one login, not seven.
Measuring actives would mean a write on ordinary requests keyed by user, which is
the same trade under a different name.

## Two separate listeners over the same events

`LogAuthEvent` and `CountAuthEvent` both fire on `Login`/`Failed`/`Lockout`.
That is deliberate, not duplication: the log is *the record* — who, from where,
at what second, kept 90 days, read by fail2ban — and the counter is *the metric*,
which is a count of nobody. Keeping them apart is what lets one store identity
and the other store none. `AlertOnAuthAnomaly` already established "another
listener over a subset of the same events" as the shape here.

All three are registered **explicitly** in `AppServiceProvider`, not by listener
discovery, because each type-hints `object` in order to fan several event classes
into one handler and discovery cannot infer that. The comment there names all
three; `VerifyDatabaseHealth` and `AlertOnFailedJob` must stay *out* of it or
they fire twice.

`CountAuthEvent` **never throws**. It runs inside authentication, so a telemetry
bug there would be a bug in signing in — the one failure this feature must not be
able to cause. A failed write logs a warning and returns, the same discipline
`AlertOnFailedJob` keeps for the same reason.

## The database reading

`DatabaseInspector` is driver-switched, and **the two paths are not peers**.
MySQL is what production runs and is the path that answers the question. SQLite
is dev and the whole test suite, and exists so local work is possible — not to be
comprehensive. `DatabaseHealth::hasEngineDetail()` is how a caller tells them
apart, and the page *says which it is looking at* rather than rendering empty
cards that read as a broken feature.

**Every MySQL query here works with `performance_schema` off**, which is how
production runs it the hosting operator's production env template to buy back ~200 MB on a 2 GB
host. `information_schema`, `SHOW GLOBAL STATUS` and `SHOW VARIABLES` are all
unaffected by that setting. Adding a P_S-dependent figure would silently reopen
a trade that was made on purpose.

Row counts on MySQL are InnoDB's own estimate, not a scan — the right call for
"is this table growing", and wrong to rely on for anything exact.

`SHOW VARIABLES` returns `innodb_buffer_pool_size` in whichever form it was
configured (`256M` here), so `Bytes::parse()` reads the suffix. A plain `(float)`
cast reads `"256M"` as 256 *bytes* and reports a healthy database as 100,000%
over its pool.

## What the limits are, and what they are not

`LimitWatch` pairs a figure with the ceiling it will eventually hit. The list is
chosen for what actually bites first on a 2 GB / 1 vCPU Linode, not for
completeness:

- **Data + indexes vs the InnoDB buffer pool.** The first real limit this box
  reaches. Past it the working set stops fitting in memory.
- **Buffer pool hit rate.** The same limit, visible earlier. Cumulative since
  server start, so it moves slowly — the page prints uptime beside it.
- **Peak connections.** `Max_used_connections` is a high-water mark, so it
  catches a spike a live reading misses.
- **`failed_jobs` and `jobs`.** Neither was ever pruned, because nothing could
  run a schedule until this feature needed one.
- **`sessions` and `cache` rows.** Both database-backed; `cache` evicts lazily on
  read and `sessions` only by `'lottery' => [2, 100]`.

The **ceilings** live in `config/finuoso.php` because each is a fact about this
deployment. The **thresholds** (75% Watch, 90% Critical) are constants in
`LimitWatch` because "three quarters of the way there is worth a glance" is a
property of how a person reads a bar, not of any one host.

An **inverted** watch measures headroom rather than usage. A 99.4% hit rate
against a 99% floor is comfortable; the raw ratio would paint every healthy cache
red. A watch with **no ceiling** is legitimate — a figure worth trending with
nothing to compare against — and is always `Ok` with no bar.

**There is deliberately no days-until-disk-full figure.** Host disk, memory and
load are out of scope for this pass, and the app container cannot see the MySQL
volume in any case. The page says so. A countdown built on a number this process
does not have would be a guess wearing a projection's clothes.

## The scheduler, and why the page checks on it

Production ran **no scheduler at all** until this feature needed one. `compose.yaml`
now carries a `scheduler` service running `schedule:work` over the tasks registered in
`routes/console.php`.

**The compose file lives on the deploy host, not in the image.** A release that
adds a scheduled task does not bring the service with it: a host on an older
compose file (including the legacy `docker-compose.prod.yml`) has to be updated
first, or the task silently never runs. `docker/deploy.sh`'s stale-host
guard covers `deploy.sh` only. The failure mode is *silence* — no error anywhere,
just a series that stops.

Which is why `StatusReport::schedulerLooksStalled()` exists and why the page
leads with it: the one surface that would notice has to be the one that says so.
It reports on a snapshot older than yesterday — not older than today, because the
scheduled run is at 09:10 UTC and between midnight and then the newest snapshot is
legitimately yesterday's.

The digest flag is folded into the **command string** in `routes/console.php`
rather than expressed as `->when()`, because a `when()` guard would skip the
whole invocation — and the snapshot must be taken every day whether or not
anybody is being mailed about it.

## Idempotency, and one cross-driver trap

`finuoso:status --snapshot` is safe to run repeatedly: the scheduler runs it
nightly, an operator may run it by hand, and a redeploy may run it again an hour
later. `captured_on` is unique (the `release_announcements.version` trick) and
the command finds-then-fills, so a later run corrects the day rather than filing
a second reading — a snapshot is a measurement, not an event.

The lookup uses **`whereDate`, not `updateOrCreate` on the raw date string**, and
this is a real trap rather than a style preference. Eloquent's `date` cast writes
through the connection's *datetime* format, so the column holds
`2026-09-13 00:00:00` while `toDateString()` produces `2026-09-13`. On SQLite
those are different strings: the match fails, the insert runs, and the unique
index throws. MySQL truncates to a `DATE` and would have hidden it entirely.
`whereDate` compiles to `date(captured_on) = ?` on both. CI's MySQL leg is what
keeps that honest.

The same discipline governs the upsert in `AuthEventCounter`: the column is named
`total` rather than `count` because the update clause is a bare `total + 1`, and
an unqualified `count + 1` reads against the SQL function on one of the two
drivers. That statement runs on the login path, where a parse error is an outage.

## The digest is not queued

`StatusDigestMail` is deliberately not `ShouldQueue` — the exception `TestMail`
already makes, for a sharper reason here: **this message reports on the queue.**
A digest saying "37 failed jobs, backlog climbing" that is itself sitting in that
backlog is the one piece of mail in this app that must not be queued.

A blank `ALERT_EMAIL` means nothing is sent rather than an error, the convention
every operator-shaped feature here follows, and what keeps all of this inert for
a deployment that has configured no mailbox.

## Two Blade traps this template hit

Both cost real output and neither raised a compile error at the point of the
mistake, so they are recorded here rather than only in the file.

**`... a day@endif` is not compiled.** Blade matches a directive at a non-word
boundary, so an `@endif` immediately after a letter is left as literal text — and
the `@if` above it is then never closed. The page dies with *"unexpected end of
file, expecting endif"* pointing at the last line, nowhere near the cause.

**`@endif (some text)` silently swallows the text.** A parenthesized group after
a directive is taken as the directive's own expression, so the words disappear
from the output with nothing anywhere to say so.

Both were rewritten as a ternary inside `{{ }}`, which has neither failure mode.
The view-compile lint in `docs/testing.md` catches the first and **cannot** catch the
second — only reading the rendered mail does.

## The backups panel is a reading, not a measurement

Everything else on this page is something the application looked up. The Backups
panel is not: the dump, its encryption, its offsite copy and the weekly restore
drill all happen in a sidecar with no PHP in it, and what the page renders is one
read-only heartbeat file that container writes. The panel's footnote says so out
loud rather than letting the reader assume the app verified anything.

Two consequences worth carrying here. **A declared backup that has never reported
is a banner, not a `LimitWatch`** — `LimitWatch::$value` is a non-nullable float
and "never" has no honest number, so `worstLimitState()` stays Ok and
`StatusReport::overallState()` is what the digest's subject reads instead. That
is the same split `schedulerLooksStalled()` already uses, one level over. And
**blank is the off switch**: a deployment that has not set `BACKUP_STATE_FILE`
says nothing at all, because a permanent red banner about a sidecar that was
never meant to exist trains the reader to ignore banners. Full reasoning in
`docs/backup-rules.md`.

## The bank sync panel watches a pivot

Connections are counted by provider × status (`StatusReport::$bankConnections`) and
drawn only once any exist. It is a stock, and never a list: no label, no
institution, no owner. Its job is the one thing an operator needs during a provider
pivot (the offered-and-served rule in `docs/bank-sync-rules.md`): the retiring
provider's Active count is the drain still to go, and a NeedsAttention count rising
on one provider is that provider failing, not its users. It added a readonly
property, which is why `CACHE_VERSION` went to v3.

Status alone cannot see the commonest trouble. A lapsed subscription, a provider
that is down or one bank wanting a sign-in leaves a connection **Active** while
every sync errors, and until 0.3.4 the operator heard of it only through the owner's
mail after `attention_mail_after_days`. So the panel also counts, per provider,
Active connections whose `failing_since` is over a day old
(`StatusReport::$bankFailing`, the **Erroring 1d+** column). `failing_since` is the
attention-mail rule's own clock (`AttentionNotifier`), so the column and the mail
agree on what trouble is. It is still a count. It is why `CACHE_VERSION` went to v5.

## The key check is a banner, like the backups

`StatusReport::$keys` (`App\Support\KeyHealth`, from `App\Services\KeyRingAudit`)
says whether the stored secrets — bank credentials, two-factor secrets and recovery
codes, the list in `App\Support\EncryptedColumns` — still open under the configured
keys. Before it, a wrong or rotated-away `APP_KEY` was found by the first sync that
failed or the first two-factor code that stopped verifying. It decrypts a **sample**,
the newest `finuoso.status.key_sample` rows per column (25), because a key change
shows in the newest rows first and the page loads on a shared vCPU; the full read is
`finuoso:rotate-key`'s, when it matters. It reports **counts only** — no row, no
owner, and nothing decrypted leaves the service — and it is the backups' shape
rather than a `LimitWatch`, for the same reason: an unreadable secret is an absence,
not a bar nearing a ceiling. Critical when any value opens under no configured key;
Watch when values open only under a previous one (a rotation left half-done), when
`APP_PREVIOUS_KEYS` holds something that is not a key, or when
`PASSKEYS_USER_HANDLE_SECRET` falls back to `APP_KEY` — the one passkey fact that
decides whether a rotation is survivable. It joins `overallState()`, so it reaches
the badge and the digest's subject line. A reading that throws is no reading (null),
never a 500. It is why `CACHE_VERSION` went to v4. The procedure it points to is
the hosting operator's hardening checklist key rotation item.

## Deliberately out of scope

- **Host metrics** (load average, memory, disk free). Load and memory are
  readable from `/proc` inside the container with no mount at all, and disk-free
  is one `disk_free_space()` call, so neither is designed out. Linode's own
  monitoring covers this today. Note the backup sidecar *can* see the MySQL
  volume, so a `disk_free_bytes` field in its heartbeat would quietly overturn
  this paragraph — which may be worth doing, as an amendment made on purpose
  rather than a key that appears in a JSON blob. `ROADMAP.md` carries it.
- **Request/route analytics, APM, an error tracker.** `ROADMAP.md` carries the
  ranked menu.
- **`users.last_seen_on`** — see the people-versus-visits rule above.

## External probing — the half that cannot live here

Nothing inside the host can tell you the host is down; if the app is down, the
digest does not send. Three external monitors cover what this page structurally
cannot. Their setup is in the hosting operator's runbook, "External monitors" (the third is
under "Backups"):

1. **Uptime:** `https://your-domain/up` polled by Better Stack, alerting
   `ALERT_EMAIL`. `/up` already proves nginx → php-fpm → Laravel → MySQL, and
   sits outside the `throttle:web` limiter precisely so it can be polled. This
   one is set up in Better Stack, not coded.
2. **TLS expiry:** your domain and its `www` name, checked daily by
   the hosting operator's TLS-expiry check, which alerts once under a quarter of the
   certificate's lifetime remains. `.app` is HSTS-preloaded, so a renewal failure
   is a total outage with no HTTP fallback. It is code rather than a SaaS setting
   because no free tier could be confirmed to still alert on expiry, and it
   carries its own Healthchecks.io heartbeat, since a scheduled workflow can stop
   running without anything failing.
3. A Healthchecks.io dead-man's switch on the nightly backup — the sidecar pings
   it at the start of each run, on success, and on failure. The page's own
   Backups panel reports the same facts in more detail, and cannot report the
   one that matters most: that the host holding the backups is gone.
