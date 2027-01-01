# Upgrade notes

How to upgrade a self-hosted install, and what each release needs from you beyond that. Most
releases need nothing more. A version with no section below needed nothing. The notes your users
see are in [CHANGELOG.md](../CHANGELOG.md), which Settings → About links.

## How to upgrade

1. **See what you run now**: Settings → About, or the `IMAGE_TAG` line in `.env`. If you are
   skipping versions, read every section below between that one and the one you are moving to,
   oldest first.
2. **Take a backup** (`docker compose exec backup bash /backup.sh --once`). The nightly one may be
   a day old, and a rollback does not undo a migration (below).
3. **Check out the release and deploy it**, from the checkout beside your `.env`:

   ```bash
   git fetch --tags
   git checkout vX.Y.Z
   docker/deploy.sh vX.Y.Z
   ```

Check out the release's tag, never `git pull`: `master` holds the next version while it is being
written. git warns that the checkout is a "detached HEAD", which is expected. The checkout comes
first because the compose files and `deploy.sh` itself live in it, and a release can change them.

`deploy.sh` checks that the release's images exist, pulls them, runs the migrations, waits until
the app is healthy and records the new tag in `.env`. If an image cannot be pulled it says why
(the tag is not built yet, or a stale `ghcr.io` login on this host is in the way) and changes
nothing. `docker/deploy.sh --check vX.Y.Z` runs only that check. If the deploy fails after it,
the script prints the commands that put the previous release back.

## Rolling back

Run the upgrade above with the older tag. That rolls back the code but not the database: a
migration that already ran stays. That is normally safe, and a release where it is not says so
in its section. To undo a migration, restore the backup from step 2 (README.md, "Backups").

## Keeping your own compose changes

Before it changes anything, `deploy.sh` compares your checkout's host files (the compose files in
`COMPOSE_FILE`, `docker/deploy.sh` and `deploy/caddy/Caddyfile`) with the release's. If they
differ, because the checkout is on another release, on `master`, or holds an edit of your own,
it stops, names the files and prints the checkout that fixes it. So a release always runs with
its own files.

To change a compose setting, put only the change in a file of your own, such as
`compose.local.yaml`, and name it last in `COMPOSE_FILE` in `.env`
(`COMPOSE_FILE=compose.yaml:compose.local.yaml`). Leave that file untracked, and undo the edit in
the original with `git checkout -- compose.yaml`. `docker compose config` shows the result. To
deploy a changed host file anyway, add `--allow-local-changes`.

## 0.6.0

**Some debt projections will change, only for people with a card on a promotional rate.** The debt advisor
now plans around the date the rate ends. Everyone else's stay as they were. **If you roll back to 0.5**, a
loan marked *Keep this debt to its regular payment* is treated as any other debt again, and its payment is
no longer in the monthly amount for debt, so check that figure on the debt Overview.

**If you set `FINUOSO_TERMS_FEES=grandfathered`**, that wording is gone, and your terms will show no
Fees section. You still owe your users what it promised. To keep it on the page, put this in a
`fees.md` of your own before you upgrade, dated the day you write it:

```markdown
---
updated: 2027-01-31
---
Finuoso is free to use today. Paid plans may be introduced in the future. If they are, you will be
told before any of them begins, and **an account opened before paid plans begin keeps a free plan**:
you can stay on it, or choose to upgrade then or at any later time. Nothing will be charged without
your agreement.
```

Then mount its directory into the `app` service and set `FINUOSO_LEGAL_PATH`, as
`.env.selfhost.example` shows, and remove the `FINUOSO_TERMS_FEES` line. This works on 0.5.0 and
later, so you can do it before the upgrade. `FINUOSO_TERMS_FEES=free` works as before, and
[fees-examples.md](fees-examples.md) has wording for other arrangements.

## 0.5.1

**Before you deploy:** nothing. The one migration adds a table that 0.5.0 never reads.

**Rolling back to 0.5.0 breaks no page and loses nothing by itself, but editing or deleting a transfer
there can.** 0.5.1 can link a card payment your bank recorded in both accounts, and 0.5.0 treats every
transfer as one you typed. Deleting either side deletes both bank transactions, and a sync does not bring
them back. Editing either side gives both the same date and memo and replaces the bank's names. So as
soon as 0.5.0 is running, take those links away:

```bash
docker compose exec -T app php artisan tinker --execute='
$rows = DB::table("transactions")->whereNotNull("transfer_id")->where("source", "!=", App\Enums\TransactionSource::Manual->value)->get(["id", "transfer_id"]);
echo DB::table("transactions")->whereIn("id", $rows->pluck("id")->merge($rows->pluck("transfer_id")))->update(["transfer_id" => null]);'
```

Both transactions stay as they are, which is how 0.5.0 would have had them, and 0.5.1 offers to link them
again when you return. It is safe to run twice.

One thing the command does not cover: on 0.5.0, leave a transfer alone if you filed it as income, or if
it brought money back to checking under a savings or spending category. 0.5.0 keeps a transfer's category on the paying side only, so editing one
can drop the category or count it the wrong way round.

## 0.5.0

**Before you deploy:** nothing is required. No compose file, `docker/deploy.sh` or Caddyfile
changed since 0.4.5, and no new `.env` key is required. The migrations add three tables
and a few columns that 0.4.x never reads.

**Rolling back to 0.4.x takes one command, and no restore.** 0.5 can save two choices that 0.4.x
does not know: a retirement strategy that keeps your current mix, which new strategies start as, and
the Loan account type. On 0.4.x one of either stops its owner's pages from opening, the dashboard
included. So as soon as the older release is running, run this:

```bash
docker compose exec -T app php artisan tinker --execute='
DB::table("retirement_strategies")->where("risk_profile", "current")->update(["risk_profile" => "custom"]);
DB::table("accounts")->where("type", 6)->update(["type" => 5]);'
```

Those strategies become Custom and go on using the accounts' own rates, and Loan accounts become
Other, which is what a loan was before. It is safe to run twice, and does nothing where neither was
used. Both stay that way when you return to 0.5, until their owner changes them.

**If anybody has connected a bank through Plaid, turn bank sync off before you roll back.** 0.4.x does
not know Plaid: the Accounts page of anyone with a Plaid connection stops opening, and the scheduled
sync stops for everyone, SimpleFIN users included. So set `BANK_SYNC_ENABLED=false` in `.env`, then
deploy the older release. Every connection is kept but none syncs, SimpleFIN's included. Set it back to
`true` once you are on 0.5 again, and run `docker compose up -d`. An install that never switched Plaid
on needs none of this.

**If you run bank sync and switch it to another provider**, such as from SimpleFIN to Plaid, do it
in this order. An install that never switches needs none of this: everyone stays on SimpleFIN.

1. Switch the new provider on with its own keys, and leave `BANK_SYNC_SIMPLEFIN` on. The old
   provider has to stay on so its connections keep syncing while their owners move. For Plaid that is
   `BANK_SYNC_PLAID=true`, `BANK_SYNC_PLAID_CLIENT_ID` and `BANK_SYNC_PLAID_SECRET` (your production
   secret), as in `.env.selfhost.example`.
2. Keep the old provider's live users on it.
   `docker compose exec app php artisan finuoso:bank-provider simplefin --keep-live --dry-run`
   counts them. Run it again without `--dry-run` to write them.
3. Set `BANK_SYNC_PROVIDER` to the new provider and run `docker compose up -d`.

Done the other way round, every SimpleFIN connection shows as moving away until step 2 runs.
Users with no live connection, including everyone who never connected a bank, get the new
provider. A kept user can move to it from their Bank connections card, but not back.
`finuoso:bank-provider <provider> <email>` puts one user on either, and `default` returns them to
the instance's. Switching the old provider off (`BANK_SYNC_SIMPLEFIN=false`) moves its last users
without a command, and their old connections stop syncing.

**Good to know:**

- Each user's day, month and year now turn over on their own clock. The browser reports the timezone
  the first time they open a page, and Settings → General changes it. There is
  nothing to configure: the server stays on UTC.
- The facts about a person now live on one page, Your Situation, in the menu under each user's name. The
  retirement planner's own are where they were in the database, and nothing needs entering again. The
  new questions (household, work, taxes) are optional and appear on the pages that use them.
- Settings → About no longer lists every release's notes. It links `CHANGELOG.md` on GitHub, which
  has them all. The release email is unchanged.
- Connecting or repairing a bank now first asks the user to agree to how their bank data is used.
  Existing connections keep syncing, and their card shows Review and agree until the owner does.
  Each agreement is recorded with the wording's version, the time, the address and the browser,
  and it stays on record after a disconnect. Closing the account erases the address and browser
  and keeps the rest, as the privacy page now says.
  `finuoso:bank-connect` asks the same at the console before it takes a token, so it now refuses
  under `--no-interaction`.
- The queue and scheduler now run as `www-data` instead of root. There is nothing to do: each start
  hands the files on their volumes to `www-data` first. If you replaced either service's `command:`
  with one that does not run `artisan queue:` or `artisan schedule:` directly, it still runs as root.
- The privacy policy and terms were revised, and they are your agreement with your users, so read
  them. They no longer say that backups are nightly, encrypted and offsite or that failed sign-ins
  alert you, since that depends on your server. If those are true of yours, say so in a `hosting.md`
  of your own; until you do, the privacy policy says you have not described how the server is run. A
  `fees.md` replaces the terms' Fees section the same way. `.env.selfhost.example` shows how, under
  `FINUOSO_LEGAL_PATH`. `FINUOSO_TERMS_FEES` works as before.
- A package of your own can make an account read-only through `App\Contracts\AccountAccess`
  (`docs/access-rules.md`). Without one, nothing changes.
- Settings → Your data can now restore an empty account from its JSON export, and the image takes
  uploads up to 10 MB for it (PHP's own default was 2 MB). The bundled nginx already allows 20 MB.
  If you put a proxy of your own in front with a smaller request body limit, raise it to at least
  10 MB, or restores of a long-kept ledger are turned away before they reach the app. A larger file
  restores from the console: `docker compose exec app php artisan finuoso:restore-user <email>
  <file>`, with the file somewhere the container can read.

## 0.4.5

**Before you deploy:** nothing is required. No compose file, `docker/deploy.sh` or Caddyfile
changed since 0.4.4, there are no migrations, and no new `.env` key is required. Rolling back to
0.4.4 needs no restore.

**Good to know:**

- If the queue or scheduler was the first to log on a new day (UTC), the app could not write to that
  day's log file, and a page that tried to log showed an error instead. Log files are now writable by
  both, and a file already in that state is repaired as the containers start.

## 0.4.4

**Before you deploy:** nothing is required. No compose file, `docker/deploy.sh` or Caddyfile
changed since 0.4.3, there are no migrations, and no new `.env` key is required. Rolling back to
0.4.3 needs no restore.

**Good to know:**

- A passkey added in Safari on an iPhone or iPad before 0.4.4 may never have been able to sign in,
  and still cannot. Its owner removes it under Settings → Security and adds it again. Every other
  passkey keeps working.
- On MySQL, a look-alike spelling of an address no longer gets its own allowance of password
  guesses. `/login` also takes as long for an address with no account as for one that has one.
- The image moves to PHP 8.4.29 and takes Debian's current security fixes, and the locked
  dependencies take phpseclib 3.0.60's and league/commonmark 2.11.1's.

## 0.4.3

**Before you deploy:** nothing is required. No compose file, `docker/deploy.sh` or Caddyfile
changed since 0.4.2, there are no migrations, and no new `.env` key is required. Rolling back to
0.4.2 needs no restore.

**New, and on wherever `ALERT_EMAIL` is set:**

- A page that breaks for someone (a server error) now mails `ALERT_EMAIL`: once per spot in the
  code per cooldown, and no more than a set number an hour across all of them. Three optional keys
  tune it, and none is in the template because the defaults suit most installs.
  `ERROR_ALERT_COOLDOWN` is the cooldown in minutes (60). `ERROR_ALERT_MAX_PER_HOUR` is the hourly
  cap (6). `ERROR_ALERT_CACHE` is the cache store that counts them (`file`). Leave it on `file`:
  the stock store is the database, which fails in the very outage the alert should report.

**Good to know:**

- A bank feed's first download no longer counts history from before the link twice. Ledgers linked
  before 0.4.3 keep the balance they have, so a user who linked a bank may need to correct an
  account's starting balance. The release notes ask them to check.
- The locked dependencies take Symfony 8.1.15's, Guzzle 7.19.1's and phpdotenv 5.8.1's security
  fixes.

## 0.4.2

**Before you deploy:** nothing is required. No compose file, `docker/deploy.sh` or Caddyfile
changed since 0.4.1, and there are no new `.env` keys. Rolling back to 0.4.1 needs no restore: three
of 0.4.2's four migrations add columns with defaults, which 0.4.1 ignores, and the fourth makes the
health comparison's tax rates nullable, which 0.4.1 reads as 0%, as it did before.

**Good to know:**

- Retirement figures can move without anyone editing them. Pre-tax accounts now count after an
  effective tax rate in retirement (15% by default, set on the plan), and an existing employer
  match becomes 100% of the contribution up to the monthly figure it already had.
- Life insurance needs can move too. Recurring costs and income are discounted by a return on the
  payout (4% by default, set per scenario), and linked pre-tax retirement money counts after tax.
- A health comparison left at 0% federal and 0% state is treated as never answered, and its
  Overview asks for the rates.

## 0.4.1

**Before you deploy:** nothing is required. No compose file, `docker/deploy.sh` or Caddyfile
changed since 0.4.0. Rolling back to 0.4.0 needs no restore: 0.4.1's one migration adds a
nullable column, which 0.4.0 ignores.

**New, and on unless you set it** (`.env.selfhost.example` explains it):

- `FINUOSO_CATEGORY_SEARCH`: category dropdowns open a filter box. Phones and short lists keep
  the browser's own dropdown. Set it to `false` to use the browser's dropdown everywhere.

**Good to know:**

- `/api/v1/glance` and the assistant's `financial_snapshot` keep their figures for the calendar
  year so far, and add the same figures over tracked months beside them. Nothing was renamed or
  removed.

## 0.4.0

**Before you deploy:** nothing is required. No compose file, `docker/deploy.sh` or Caddyfile
changed since 0.3.7, and every new feature below is off until you turn it on. Rolling back to
0.3.7 needs no restore: 0.4.0's migrations only add tables and columns, which 0.3.7 ignores.

**New, and off until you set them** (`.env.selfhost.example` explains each):

- `FINUOSO_MCP_ENABLED`: lets a user connect an AI assistant that speaks MCP to read their
  figures at `/mcp`, read-only, after approving it on a consent screen. It signs tokens with the
  `PASSPORT_PRIVATE_KEY` / `PASSPORT_PUBLIC_KEY` pair, so set those too, even with
  `FINUOSO_API_ENABLED` off. A hosted assistant reaches `/mcp` from the internet, so the install
  needs a public HTTPS address. Its vendor sends every user's traffic from a few shared
  addresses: if a ban tool such as fail2ban counts 401s or 429s per address in front of the app,
  leave `/mcp`, `/oauth/token` and `/oauth/register` out of the count, or one user's expired
  token bans everyone's assistant. The app limits and disconnects a misbehaving connection itself.
- `FINUOSO_PROMPTS_ENABLED`: a one-time message on the first page after a sign-in, such as a
  welcome or a closed month to review.
- `FINUOSO_DIGEST_ENABLED`: a Monday email to anyone who has not signed in for 22 days. It needs
  working mail and the `scheduler` service. Its first Monday mails everyone already quiet at once;
  `docker compose exec app php artisan finuoso:send-digest --dry-run` says how many, before your
  mail provider's daily cap finds out.

**Good to know:**

- Life insurance, health insurance and the new giving planner are now optional tools, which each
  person turns on in Settings → Tools. Accounts that exist when you upgrade keep both insurance
  tools; a new account starts with none. `FINUOSO_MODULES` limits which tools the install offers
  (`life-insurance`, `health-insurance`, `giving`, or `none`). Commented out, it offers all three.
  A tool you stop offering is hidden and its data kept.
- New accounts are walked through a first-run setup (categories, accounts, a first budget), and
  invitations now stay open 14 days rather than 7.
- Every page and email footer links "Source Code" to this version's source. If you run changed
  code, the AGPL asks you to offer your users your source: publish it and set
  `FINUOSO_SOURCE_URL` to it.
- The privacy policy describes the digest and connected assistants. If other people use your
  install, read it.

## 0.3.7

**Before you deploy:** nothing is required. `docker/deploy.sh` changed, and checking out the tag
brings the new copy.

**Good to know:**

- The release images are public, so a refused pull is no longer about a missing login. `deploy.sh`
  now says it is a wrong `GHCR_OWNER` or a stale ghcr.io login (`docker logout ghcr.io` clears it).
- In a clone, `deploy.sh --check` and its advice for an older script now name `docker/deploy.sh`
  and the tag checkout, instead of a `./deploy.sh` beside `.env`.

## 0.3.6

**Before you deploy:** nothing is required, unless `TRUSTED_PROXIES=*` sits behind a proxy on
another machine with a public address.

- Under `*`, the app now takes the client's address from the bundled nginx, which accepts a
  forwarded address only from a proxy on a private network (or this host). The tls profile's Caddy
  and a proxy on your own LAN are covered, and so is a client reaching `HTTP_PORT` directly: it can
  no longer claim another address to get round the sign-in limits.
- A proxy with a public address is not covered: with `*`, every visitor would look like that one
  address and share one sign-in limit. List its address in `TRUSTED_PROXIES` instead
  (comma-separated). `.env.selfhost.example` explains both. To check after the deploy, sign in and
  look for your own address as the `ip` on the `Login` line of
  `docker compose exec app tail storage/logs/auth.log`.

**Good to know:**

- Changing or resetting a password, and Settings → Security → *Sign out everywhere else*, now end
  every other session and remember-me cookie and disconnect every connected app. The mobile app
  and any assistant have to sign in again.
- Three optional `.env` keys, each with a default: `FINUOSO_LOGIN_ACCOUNT_LIMIT` (sign-in attempts
  an hour on one account from every address together, 30), `AUTH_ALERT_MAX_PER_HOUR` (alert mails
  an hour in total, 6) and `BANK_SYNC_UNLINKED_RETENTION_DAYS` (how long a bank account never
  linked to a ledger keeps its transactions, 90).
- Teller has shut down and is gone. Its `TELLER_*` keys can be deleted, and a migration disconnects
  any connection still using it.
- Stored account email addresses are lowercased. If two accounts differ only in capitals, which only
  SQLite allows, neither is changed and a warning naming both ids is logged.
- The privacy policy was revised again. If other people use your install, read it.

## 0.3.5

**Before you deploy:** nothing is required.

- Optional: set `FINUOSO_OPERATOR_NAME` in `.env` to your name, so the privacy policy and terms say
  who runs your install. Without it they say no operator has been named. Two more optional keys,
  `FINUOSO_GOVERNING_LAW` and `FINUOSO_TERMS_FEES`, add those sections to the terms.
  `.env.selfhost.example` explains all three.

**Good to know:**

- The privacy policy and terms were revised. If other people use your install, read them.
- `deploy.sh` now checks your host files against the release (see "Keeping your own compose
  changes" above).
- If the client API is on, an app left unused for more than about eight days signs in again once.
  Two optional keys, `FINUOSO_API_TOKEN_LIMIT` and `FINUOSO_API_TOKEN_IP_LIMIT`, tune its sign-in
  limits.

<!--
Template for a release's section. Add one in the release commit only when the release needs
something from whoever runs the install (a host file changed, an .env key to set) or changes
something they would notice. Leave out what happens on its own, such as migrations. Newest
first, below the general sections.

Keep the heading exactly "## X.Y.Z": tests/Unit/ReleaseObligationsTest.php finds a version's
section by it.

## X.Y.Z

**Before you deploy:** nothing is required.   (or numbered steps, each with a way to check it)

**Good to know:**

- One line per change an operator would notice.
-->
