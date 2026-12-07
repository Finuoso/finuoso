# Upgrade notes

What a release needs from you beyond the usual upgrade. Most releases need nothing more. The notes
your users see are in the app, under Settings → About.

## How to upgrade

```bash
git fetch --tags
git checkout vX.Y.Z
docker/deploy.sh vX.Y.Z
```

Always check out the release's tag, and never `git pull`: `master` holds the next version while it
is being written. git warns that the checkout is a "detached HEAD"; that is expected.

`deploy.sh` checks that the release's images exist, pulls them, runs the database migrations, waits
until the app is healthy and records the version in `.env`. If something fails it says what, and
prints the commands that put the previous release back.

Skipping versions? Read each section below between the version you run and the one you are moving
to, oldest first.

## Rolling back

Run the upgrade above with the older tag. That rolls back the code but not the database: a
migration that already ran stays. That is normally safe, and a release where it is not says so in
its section.

## Keeping your own compose changes

`deploy.sh` refuses to deploy if your checkout's host files (the compose files in `COMPOSE_FILE`,
`docker/deploy.sh` and `deploy/caddy/Caddyfile`) differ from the release's, and names the ones that
do. That way a release always runs with its own files.

To change a setting in a compose file, put only the change in a file of your own, such as
`compose.local.yaml`, and name it last in `COMPOSE_FILE` in `.env`
(`COMPOSE_FILE=compose.yaml:compose.local.yaml`). Leave that file untracked, and undo the edit in
the original with `git checkout -- compose.yaml`. `docker compose config` shows the result. To
deploy a changed host file anyway, add `--allow-local-changes`.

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
