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

## 0.3.5 (unreleased)

**Files to refresh:** none.

**Your privacy policy and terms change.** Both documents in `resources/legal/` were revised and
now carry their own date:
- the privacy policy names all three cookies, the browser's local storage, the web server's
  request logs and the feedback form;
- the terms add an 18-or-older section, and say that a change applies once its version is running
  and that continued use means agreement.

The invitation page now says, beside **Create account**, that creating the account agrees to the
terms. Read both documents before you deploy. If `FINUOSO_PRIVACY_URL` or `FINUOSO_TERMS_URL`
points at a document you host yourself, that document is unchanged, and the invitation page links
to it.

**New `.env` keys, all optional.** They say who runs your install and what you promise, so no
default could be right for you. `.env.selfhost.example` has all three under "Who runs this
install".

- `FINUOSO_OPERATOR_NAME` — you, a person or a company. Both documents open by naming you and
  call you "the operator" after that. **Unset, they say that no operator has been named**, which
  your users will read, so set it before you deploy. Quote a value with spaces or a comma.
- `FINUOSO_GOVERNING_LAW` — the jurisdiction, worded to follow "the laws of", such as
  `"the State of Illinois"`. It adds a Governing law section to the terms. Unset, there is none.
- `FINUOSO_TERMS_FEES` — `free` or `grandfathered`. It adds a Fees section to the terms, and the
  wording of each is in `app/Http/Controllers/LegalController.php`. Unset, there is none.

Set them before `docker/deploy.sh v0.3.5`, which recreates the containers; a key changed later
takes `docker compose up -d app`. Setting them early is harmless, since 0.3.4 ignores them. Confirm with
`curl -s <your address>/terms | grep -oE 'run by <strong>[^<]*|<h2>(Fees|Governing law)</h2>'`,
which prints your name, then each section you set.

The footer now reads "© <year> Finuoso Labs, LLC. Free software under the GNU AGPL." That line
names the software's copyright holder and is the same on every install. Who runs yours is
`FINUOSO_OPERATOR_NAME`.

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
