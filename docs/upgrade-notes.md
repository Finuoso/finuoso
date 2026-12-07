# Upgrade notes

What a release needs from you **beyond** `docker/deploy.sh vX.Y.Z`. Most releases need nothing
else. A release that does gets a section here, newest first, headed by its version.

The notes users see inside the app are `about.changelog` in `config/finuoso.php` (Settings →
About). This file is for whoever runs the install.

## The ordinary upgrade

```bash
git fetch --tags
git checkout vX.Y.Z
docker/deploy.sh vX.Y.Z
```

The checkout matters: the compose files and `deploy.sh` itself live in it, and a release can
change them. It names a tag, never a branch, so the checkout sits on the release itself, and
git warns at length that this is a "detached HEAD". That warning is expected; a deployment is
meant to sit there. Never `git pull`: it follows `master`, which carries the next version while
it is written.

The script compares the checkout's host files (each file in `COMPOSE_FILE`, `docker/deploy.sh`
and `deploy/caddy/Caddyfile`) with the tag, and refuses before it changes anything if they
differ, naming the files and printing the checkout that fixes it. `--allow-local-changes`
deploys a host file you changed on purpose. Then it pulls the images, runs the migrations (the
`release` container), waits for the health check, and records the new tag in `.env`. If the
health check fails it prints the commands that put the previous release back.

## Rolling back

Rolling back is the ordinary upgrade with the older tag. A failed deploy prints these commands
with the tag filled in:

```bash
git checkout vX.Y.Z
docker/deploy.sh vX.Y.Z
```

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

**Files to refresh:** `docker/deploy.sh`, which checking out `v0.3.5` does.

**Move an install off `master`.** Until this release the README cloned the default branch and
upgraded with `git pull`, so an install that followed it sits on `master`. That branch carries
the next version while it is written, and its compose files can change before its images exist.
From 0.3.5 on, an install sits on a release tag. Move it once, with the ordinary upgrade:

```bash
git fetch --tags
git checkout v0.3.5
docker/deploy.sh v0.3.5
```

git warns that the checkout is a "detached HEAD"; that is expected. Confirm with `git status`,
whose first line should read `HEAD detached at v0.3.5`.

If the checkout refuses because your local changes would be overwritten, you edited a compose
file. Move the edit into a file of its own that holds only what you changed, such as
`compose.local.yaml`, and name it last in `COMPOSE_FILE` in `.env`
(`COMPOSE_FILE=compose.yaml:compose.local.yaml`, or with `compose.mysql.yaml` between them).
Compose layers it over the release's files, the same way `compose.mysql.yaml` is layered.
`git diff compose.yaml` shows what you changed. Once the new file carries it,
`git checkout -- compose.yaml` drops the edit and the checkout above goes through. Leave the
new file untracked: a committed one is not in the release's tag and would vanish when you check
the tag out. Confirm with `docker compose config`, which should show your setting.

`deploy.sh` now refuses to deploy a release whose host files differ from the checkout's: each
file in `COMPOSE_FILE`, `docker/deploy.sh` and `deploy/caddy/Caddyfile`, uncommitted edits
included. An untracked layer file is left alone. `--allow-local-changes` deploys a host file
you changed on purpose, and prints which ones differ. A copy of `deploy.sh` older than 0.3.5
deploys 0.3.5 without the check, which is why it is not a new `SCRIPT_VERSION`.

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

**If the client API is on (`FINUOSO_API_ENABLED`).** Nothing to do, but two things change:

- A migration revokes refresh tokens whose app had dropped off Settings → Security's *Connected
  apps* card while its token still worked (an app left idle for more than about eight days).
  Those apps sign in again. The daily `passport:purge` now keeps a token row for the refresh
  lifetime plus a week, so it does not happen again.
- `/oauth/token` is limited per app per address, not per address alone, so many phones behind
  one carrier address no longer share one allowance. Two optional keys,
  `FINUOSO_API_TOKEN_LIMIT` (60 a minute) and `FINUOSO_API_TOKEN_IP_LIMIT` (600), are listed in
  `.env.selfhost.example`; most installs never set them.

## 0.3.0

**Files to refresh:** `docker/deploy.sh`, `compose.yaml` and, if you use it, `compose.mysql.yaml`
— the compose files **in the same step**, which checking out the tag does. The nightly `backup` service moved from `compose.mysql.yaml`
into `compose.yaml`, so it now runs on every install, SQLite included, and writes to new
`backups` and `backup-state` volumes. A new copy of one file beside an old copy of the other
leaves `backup` without an image and the pull fails. Confirm with
`docker compose config --services`, which should list `backup`.

`deploy.sh` now checks every image with the registry before it changes anything, and names the
reason a tag cannot be pulled (never pushed, still building, credentials, network) instead of
Docker's bare "not found". `./deploy.sh --check vX.Y.Z` runs only that check. The release
bumps its `SCRIPT_VERSION`, so deploying 0.3.0 with the old copy is refused and prints how to
take the new one out of the image. Checking out the tag has already refreshed it. Its state files,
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
