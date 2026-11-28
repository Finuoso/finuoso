# Contributing to Finuoso

Thanks for helping. A few things that will save a round trip.

## Before you start

- Read `ROADMAP.md`: it lists enhancements already agreed or deliberately rejected.
- Most design decisions are recorded as **named rules** in `docs/*-rules.md` (and
  `docs/frontend-rules.md` for front-end mechanics), each recording a simpler implementation that
  failed. Read the file for the surface you are changing before changing it.
- `docs/architecture.md` is the map: the stack, the cross-cutting rules and an index of the
  per-surface rule files. `docs/routes.md` lists every page and the controller behind it.
- Open an issue first for anything larger than a small fix.

## Running it

Development uses Docker Compose (`compose.dev.yaml`; set `COMPOSE_FILE=compose.dev.yaml` in
your `.env`). See `docs/architecture.md` for the full command list.

## Tests

Run the suite with compact output; the default printer is very noisy:

```bash
docker compose exec -T app php artisan test --compact 2>&1 | sed -e 's/\x1b\[[0-9;]*m//g'
docker compose exec -T node npm test      # JavaScript
```

Blade templates are not linted by the suite; after touching them run the compile-and-lint
recipe in `docs/testing.md`.

## Pull requests

- Open pull requests against `master`, where the next minor version is developed. The current
  release line has its own branch (today `0.3.x`); if your fix should also ship there, say so in
  the pull request and it will be carried across.
- Keep a change focused and add or update tests.
- Money is `DECIMAL(12,2)`; every domain table carries `user_id` and models use `BelongsToUser`.
  `user_id` must never be added to a `$fillable`.
- By contributing you agree your work is licensed under the project's AGPL-3.0 license.

## Conduct

See `CODE_OF_CONDUCT.md`.
