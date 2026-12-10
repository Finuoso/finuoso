# Testing

- **Run the suite with `--compact` and strip the colour codes.** The default printer emits a
  line per test, nearly all of it ANSI escapes, and buries the one failure you are looking for:
  ```bash
  docker compose exec -T app php artisan test --compact 2>&1 | sed -e 's/\x1b\[[0-9;]*m//g'
  ```
  A failure still prints its assertion diff, file, line and surrounding source. A targeted
  `--filter` run needs neither flag. `--parallel` is deliberately unused: it requires
  `brianium/paratest`, which is not a dependency. `.github/workflows/tests.yml` keeps the verbose
  form on purpose, since a human reads a failed build log. `phpunit.xml`'s `<ini
  name="memory_limit" value="512M"/>` exists because PHP's stock CLI default (128M) is
  exhausted partway through the full suite as memory accumulates over ~1,600 sequential
  tests — raising it scopes the fix to `php artisan test`/phpunit only, leaving the app's
  own php.ini (and its production opcache settings) untouched.
- **CI is the authoritative run**: the suite runs on every push to master across three legs
  (8.4/SQLite, 8.5/SQLite, 8.4/MySQL) plus a nightly cron.
- `tests/Unit` — anything decidable without a request: service math, CSV parsing, category
  matching, guidance evaluation, enum/copy agreement
- `tests/Feature` — mostly one file per page/feature, SQLite `:memory:` via `phpunit.xml`. The
  exceptions pin a **cross-cutting invariant** rather than a page, and are usually the only
  enforcement a rule in `docs/architecture.md` has: `ModalFormTest`, `FooterTest`,
  `EmptyStateTest`, `AccountNumberHintTest`, `SecurityHeadersTest`, `DatabaseDriverTest`,
  `YearMemoryTest`/`MonthMemoryTest`
- **MySQL is covered in CI**, not left as a pre-deploy ritual: `tests.yml` runs the suite against
  a `mysql:8.4` service on PHP 8.4 (what `Dockerfile.prod` ships) to catch dialect drift — decimal
  casts returning strings, strict mode. Real environment variables override `phpunit.xml`'s `<env>`
  pins, and `DatabaseDriverTest` asserts that actually happened, so the job cannot pass quietly on
  SQLite. To reproduce locally, run a `mysql:8.4` container on `finuoso_default` and pass the same
  `DB_*` plus `EXPECT_DB_DRIVER=mysql` to `docker compose exec app php artisan test --compact`.
- `TestCase::setUp()` calls `withoutVite()`. Every layout calls `@vite`, so without it the whole
  feature suite depends on someone having run `npm run build` first — true on a dev machine, false
  on a fresh clone and in CI, where it turned every page-rendering test into a 500. A broken asset
  build still fails `release.yml`, which actually builds the image.
- `TestCase::setUp()` also calls `Cache::flush()`. `RefreshDatabase` resets the database and
  nothing reset the cache, while `CACHE_STORE=array` lives for the whole process — harmless when
  the only cache use was an auth-anomaly cooldown, and not once `GuidanceEvaluator` began caching
  a snapshot **keyed by user id**, since `RefreshDatabase` hands the next test a fresh user with
  the same id. One test then read another's guidance and the failure pointed at the rules.
- **JavaScript has its own runner**, added 2026-08-24: `npm test` (vitest + jsdom, config in
  `vitest.config.js`, its own `js` job in `tests.yml`). It is separate from the PHP suite on
  purpose — it needs no PHP, no database and no browser, and the PHP suite renders Blade but
  never runs a line of the JS that Blade loads, so a module like `money-cell.js` (the shared
  autosave loop behind both editable grids) was covered by nothing at all.
  ```bash
  docker compose exec -T node npm test          # or: npx vitest run
  ```
  Tests live beside their module as `resources/js/<name>.test.js`; a test of something that is
  not a module lives in `tests/js/` — today only `api-contract.test.js`, which validates the client
  API's fixtures against its OpenAPI description (the compatibility rule in `docs/api-rules.md`).
  **jsdom implements no layout**, so anything reading `offsetParent`, `getBoundingClientRect()` or `scrollWidth`
  reads zero or null and has to be given that fact by hand — `money-cell.test.js` defines
  `offsetParent` in a `beforeEach`, without which `focusSibling()` finds nothing, focus never
  moves, and the very blur its regression test is about never fires. `payment-curve.test.js` needed
  the same treatment for a different absence — jsdom has **no `ResizeObserver`**, and `mount()`
  constructs one unconditionally, so it throws before the readout it is testing is ever written;
  `vi.stubGlobal` supplies it. So does `modal-form.test.js` for a third: jsdom has **no
  `CSS.escape`**, which `findField()` builds every selector with. `grid-zoom.test.js` and
  `sticky-head.test.js` go furthest: jsdom has no `CSS.supports` either, and they model layout
  outright — the scroller's widths in its own zoomed pixels, every rect the module reads, and a
  captured `ResizeObserver` callback to play a rotation. Both modules keep state at module scope
  and listen on `document`, so each test imports a fresh copy (`vi.resetModules()`) and removes
  the last copy's listeners, or a stale one counts every click twice.
- **Blade is not covered by any of it, and `view:cache` does not lint.** The suite renders only
  the templates a test happens to hit, and `php artisan view:cache` compiles a malformed one
  without complaint — it 500s at runtime instead. Compile the lot and run PHP's own linter over
  the output after touching templates:
  ```bash
  docker compose exec app sh -c 'php artisan view:clear >/dev/null && php artisan view:cache >/dev/null
    for f in storage/framework/views/*.php; do php -l "$f" >/dev/null || echo "BAD: $f"; done
    php artisan view:clear >/dev/null'
  ```
- **Blade compiles component tags *and directives* before it strips comments.** Writing either in
  prose — inside a `{{-- --}}` block, inside a JS comment, anywhere in a `.blade.php` file —
  renders it for real, and an unclosed one compiles to invalid PHP and 500s the page. Write
  component names without the angle brackets and directive names without the `@` in every comment;
  the lint above is what catches it when you forget. The directive half bites hardest with `@php`:
  a comment mentioning `@endphp` terminated an *inline* `@php(...)` two hundred lines earlier and
  swallowed the page between them into one PHP tag. Relatedly, **never mix the inline `@php(...)`
  and block `@php`/`@endphp` forms in one file** — the block regex matches from the first inline
  directive to the block's terminator. Match whichever form the file already uses.
