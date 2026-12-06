# Finuoso

A personal-finance web app you run yourself: budget planning, monthly expense tracking, budget
reports, savings goals, a retirement projection, a debt payoff advisor, a life-insurance needs
planner, a health-insurance plan comparison, and a dashboard that summarizes all of it.

## Installing

You need a machine with Docker and Docker Compose v2. Nothing else: no PHP, no Node and no
database server, because the application runs from published images.

Clone the newest release, which is the one marked "Latest" on the repository's Releases page,
in place of `v1.0.0`:

```bash
git clone --branch v1.0.0 <this repository> finuoso && cd finuoso
cp .env.selfhost.example .env
```

git answers with a long warning that you are in "detached HEAD" state. That is expected: the
checkout sits on the release itself rather than on a branch, which is where an install is meant
to stay. Do not run `master`; it carries the next version while that is being written.

Then fill in four lines of `.env`:

- **`IMAGE_TAG`**: the release you cloned, for example `v1.0.0`. After this first time,
  `docker/deploy.sh` writes this line for you.
- **`APP_KEY`**: generate it once, and keep it safe:
  ```bash
  docker run --rm --entrypoint php ghcr.io/finuoso/finuoso-app:<IMAGE_TAG> artisan key:generate --show
  ```
- **`APP_URL`**: the address people will type into the browser. The default,
  `http://localhost:8080`, only works from the machine itself.
- **`PASSKEYS_USER_HANDLE_SECRET`**: any long random string, set before anyone registers a
  passkey and never changed afterwards. Keep it with `APP_KEY`:
  ```bash
  openssl rand -base64 32
  ```

Start it, then read the setup code it prints:

```bash
docker compose up -d
docker compose logs release
```

Open the address shown there (`APP_URL/setup`), type the setup code, and choose your name, email
address and password. That account is the administrator. The page closes for good once it
exists, and only someone who can read the install's logs can use it, so an install that is on
the Internet before you reach it cannot be claimed by someone else. Finuoso asks an administrator
to turn on two-factor sign-in before the admin pages open. To add someone else,
send them an invitation:

```bash
docker compose exec app php artisan finuoso:invite someone@example.com
```

It prints the link they open to create their account. Once mail is configured in `.env`, add
`--send` to have Finuoso email the link to them.

Everything comes back on its own after a reboot.

### What `docker compose up` runs

| Container | What it does |
|---|---|
| `release` | Runs the database migrations, then exits. Everything else waits for it to finish |
| `app` | The application |
| `queue` | Sends mail: invitations, password resets and alerts |
| `scheduler` | Runs the daily and weekly housekeeping tasks |
| `nginx` | Answers on `HTTP_PORT` (8080 by default) |

The data lives in Docker volumes: `database` (a SQLite file), `storage-app` (uploads waiting
to be imported) and `logs`.

### HTTPS

Passkeys and Google sign-in only work over HTTPS, so any install used from more than one
machine should have it.

- **On a machine reachable from the Internet**, Finuoso can get its own certificate. Point a
  domain's DNS at the machine, open ports 80 and 443, and set these in `.env`:
  `COMPOSE_PROFILES=tls`, `DOMAIN`, `TRUSTED_PROXIES=*` and `SESSION_SECURE_COOKIE=true`, with
  `APP_URL`, `WEBAUTHN_ID` and `WEBAUTHN_ORIGINS` changed to the domain. Then run
  `docker compose up -d` again.
- **Behind a reverse proxy you already run**, point the proxy at `HTTP_PORT` and set the same
  four lines, leaving out `COMPOSE_PROFILES` and `DOMAIN`.

### MySQL instead of SQLite

SQLite suits a household. For more users, use MySQL: set `COMPOSE_FILE=compose.yaml:compose.mysql.yaml` and the `DB_*` lines as
`.env.selfhost.example` describes. Do this **before** anyone signs in, because switching later
does not move any data. Backups work the same way on either.

### Backups

Finuoso backs up its database every night at 08:30 UTC (`BACKUP_AT`) without being asked. The
`backup` container takes a consistent copy while the app keeps running, checks that the copy
opens as a database, and keeps fourteen days of them in the `backups` volume. The admin status
page (`/settings/status`) reports each night's result, and a backup that stops shows up there
as a warning.

Out of the box those copies are **not encrypted and never leave this machine**. That covers a bad
upgrade or something deleted by mistake, but not losing the machine itself. Two settings in
`.env` cover that too:

- **`BACKUP_AGE_RECIPIENTS`**: an [age](https://age-encryption.org) public key. Every copy is
  then encrypted to it. Make the key pair **on another machine** (`age-keygen -o finuoso.key`),
  keep `finuoso.key` somewhere safe away from this server, a password manager say, and put
  only the `age1…` public key it prints here. The server can then write backups but not read
  them, so someone who takes over the server does not get your history with it.
- **`BACKUP_REMOTE`** and the `RCLONE_CONFIG_OFFSITE_*` lines: where encrypted copies are also
  sent each night, using [rclone](https://rclone.org). The default type is Backblaze B2
  (`BACKUP_REMOTE=offsite:your-bucket`, plus the account and key); another storage provider
  is `RCLONE_CONFIG_OFFSITE_TYPE` and rclone's own settings for it. Nothing is sent until a
  recipient is set.

To restore, list what you have, then load one. A copy restored beside the live database can be
looked at while Finuoso keeps running:

```bash
docker compose run --rm --entrypoint bash backup /restore.sh --list
docker compose run --rm --entrypoint bash -v /path/to/finuoso.key:/key:ro backup \
    /restore.sh --identity /key --into /backups/check.sqlite <name from the list>
```

Replacing the live database needs Finuoso stopped first:

```bash
docker compose stop app queue scheduler
docker compose run --rm --entrypoint bash -v /path/to/finuoso.key:/key:ro backup \
    /restore.sh --identity /key --into /var/www/html/database/data/database.sqlite \
    --yes-overwrite-live <name>
docker compose start app queue scheduler
```

Leave out `--identity` for a copy taken before a key was set (its name ends `.gz`, not `.age`).
On MySQL, `--into` names a database instead of a file.

Keep a copy of `.env` somewhere else too. Without the `APP_KEY` it holds, a restored database
cannot be read in full. How the backup works, and why, is in `docs/backup-rules.md`.

## Upgrading

```bash
git fetch --tags
git checkout v1.2.0
docker/deploy.sh v1.2.0
```

The checkout comes first because the compose files and `deploy.sh` itself live in it, and a
release can change them. git's "detached HEAD" warning is expected here too. Then the script
checks that the release's images exist, pulls them, runs its migrations, waits until it is
healthy, and records the new tag in `.env`. If an image cannot be pulled it says why (the tag
isn't built yet, or the registry login has expired) and changes nothing.
`docker/deploy.sh --check v1.2.0` runs only that check. If the deploy fails after that, it
prints the commands that put the previous release back: the same checkout and deploy, with
the older tag.

Before it changes anything, the script compares this checkout's host files (the compose files
in `COMPOSE_FILE`, `docker/deploy.sh` and `deploy/caddy/Caddyfile`) with the release being
deployed. If they differ, because the checkout is still on another release, on `master`, or
holds an edit of your own, it stops, names the files and prints the checkout that fixes it.
A change of your own to a compose file belongs in a separate file added to `COMPOSE_FILE`.
If you changed a host file on purpose, add `--allow-local-changes` to deploy it as it is.
An install cloned before 0.3.5 sits on `master`, and `docs/upgrade-notes.md` (0.3.5) says how
to move it. Before skipping several releases at once, read that file too.

## Developing

Contributors use a different stack, `compose.dev.yaml`. It builds from this checkout and
serves with live reload on `:8000`. Put `COMPOSE_FILE=compose.dev.yaml` in your `.env` (copied
from `.env.example`, not the self-host template) and run `docker compose up --build`.
`docs/architecture.md` covers the architecture and indexes the design rules under
`docs/*-rules.md`; `docs/testing.md` covers how to run the tests.

## License and security

Copyright © 2026 Finuoso Labs, LLC.

Finuoso is free software under the [GNU Affero General Public License v3.0](LICENSE)
(`AGPL-3.0-only`). If you run a modified version as a network service, the AGPL requires you to
offer its users the corresponding source.

To report a vulnerability, follow [SECURITY.md](SECURITY.md). Contributions are covered by
[CONTRIBUTING.md](CONTRIBUTING.md).
