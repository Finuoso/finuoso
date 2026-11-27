# Upgrade notes

What a release needs from you **beyond** `docker/deploy.sh vX.Y.Z`. Most releases need nothing
else. A release that does gets a section here, newest first, headed by its version.

The notes users see inside the app are `about.changelog` in `config/finuoso.php` (Settings →
About). This file is for whoever runs the install.

## The ordinary upgrade

```bash
git pull
docker/deploy.sh vX.Y.Z
```

`git pull` matters: the compose files and `deploy.sh` itself live in the checkout, and a release
can change them. The script pulls the images, runs the migrations (the `release` container),
waits for the health check, and records the new tag in `.env`. If the health check fails it
prints the command that puts the previous release back.

## Rolling back

Rolling back rolls back **code, not schema**. Migrations that already ran are not reversed by
pointing at an older image. Releases are written so that is normally safe; if a release's
section below says it contains a destructive migration, restore from a backup instead.

## Skipping releases

Read every section below that is newer than the version you run now, oldest first, before you
deploy the target tag. A version with no section needs nothing more.

## What a section contains

A section is added in the release commit whenever the release changes a host-side file (the
compose files, `docker/deploy.sh`, `deploy/caddy/Caddyfile`) or adds an `.env` key that has to
be set. It lists the exact files to refresh and the keys to add, with a way to confirm each.

## 0.3.0

**Files to refresh:** `docker/deploy.sh`, `compose.yaml` and, if you use it, `compose.mysql.yaml`
— the compose files **in the same step**, which `git pull` does. The nightly `backup` service moved from `compose.mysql.yaml`
into `compose.yaml`, so it now runs on every install, SQLite included, and writes to new
`backups` and `backup-state` volumes. A new copy of one file beside an old copy of the other
leaves `backup` without an image and the pull fails. Confirm with
`docker compose config --services`, which should list `backup`.

`deploy.sh` now checks every image with the registry before it changes anything, and names the
reason a tag cannot be pulled (never pushed, still building, credentials, network) instead of
Docker's bare "not found". `./deploy.sh --check vX.Y.Z` runs only that check. The release
bumps its `SCRIPT_VERSION`, so deploying 0.3.0 with the old copy is refused and prints how to
take the new one out of the image. `git pull` has already refreshed it. Its state files,
`.deploy-history` and `.deploy.lock`, sit beside `.env` and are git-ignored.

On MySQL, check that `DB_CONNECTION=mysql` is in your `.env`: the backup follows that key and
dumps SQLite without it. The `BACKUP_*` keys in `.env.selfhost.example` are optional; with none
set the backup still runs nightly and keeps its files, unencrypted, on the `backups` volume
until `BACKUP_AGE_RECIPIENTS` is set.

**New `.env` keys, all optional.** With none set, nothing new is offered or scheduled.

- `BANK_SYNC_ENABLED=true` turns on bank sync through SimpleFIN Bridge. It needs the `queue` and
  `scheduler` services `compose.yaml` already runs. Confirm with
  `docker compose exec app php artisan schedule:list`, which should list `finuoso:bank-sync`.
- `BANK_SYNC_SIMPLEFIN_HOSTS` is the list of Bridge hosts a setup token may name. Leave it unset.
  The default includes `beta-bridge.simplefin.org`, which despite its name is where real setup
  tokens point; an earlier version of this note said to narrow the list to `bridge.simplefin.org`,
  and that refuses every connection. If you set it, delete the line and recreate `app`, `queue`
  and `scheduler`.
- `FINUOSO_API_ENABLED=true` turns on the client API, and then needs `PASSPORT_PRIVATE_KEY` and
  `PASSPORT_PUBLIC_KEY`. `docs/api-rules.md`, "Signing keys", has the commands. No app uses the
  API yet, so most installs leave it off.

Bank connections are encrypted with `APP_KEY`. Change that key only through
`APP_PREVIOUS_KEYS` and `php artisan finuoso:rotate-key`, or every connection has to be made
again.
