# Testing

**The tests run in the developer stack, not a self-hosted one.** The published image is built
with `composer install --no-dev`, so it carries no PHPUnit, and `php artisan test` fails there.
Clone the repository, copy `.env.example` (not the self-host template) to `.env`, add
`COMPOSE_FILE=compose.dev.yaml` to it, and run `docker compose up --build`. Every command below runs
against that stack.

| To run | Command |
|---|---|
| The PHP suite | `docker compose exec -T app php artisan test --compact 2>&1 \| sed -e 's/\x1b\[[0-9;]*m//g'` |
| One test class | `docker compose exec app php artisan test --filter=AssetTest` |
| The JavaScript suite | `docker compose exec -T node npm test` (or `npx vitest run`) |
| The Blade lint | the recipe under "Blade" below |
| The PHP suite on MySQL | the recipe under "MySQL" below |
| The log file permissions and the workers' user, in a built app image | `docker/php/log-permissions-test.sh <image>` |

## The PHP suite

- **Use `--compact` and strip the colour codes.** The default printer emits a line per test,
  nearly all of it ANSI escapes, and buries the one failure among more than 3,000 tests. A
  failure still prints its assertion diff, file, line and surrounding source. A `--filter` run
  needs neither. `--parallel` is unused: it needs `brianium/paratest`, which is not a dependency.
  `.github/workflows/tests.yml` keeps the verbose form, since a person reads a failed build log.
- **`phpunit.xml` raises `memory_limit` to 512M** because PHP's CLI default (128M) runs out
  partway through the suite. Setting it there scopes it to the tests and leaves the app's own
  `php.ini` and its production opcache settings alone.
- **A mail test that fails only locally, after a mail template changed, is a stale compile.**
  Clear `storage/framework/testing/views/` (`phpunit.xml`'s `VIEW_COMPILED_PATH`) and run it
  again. Since laravel/framework 13.46 a Markdown mail's text part compiles to its own file,
  named for its echo format, but the engine remembers a template as fresh by its path alone. So
  within one process the second part can load a compile left by the template's older source
  without checking it. CI starts empty, and production clears compiled views on every start
  (`view:cache`), so neither meets it. Found 2026-12-12; a framework bug, not reported upstream.
- **CI is the authoritative run:** every push to master, across PHP 8.4, 8.5 and 8.6 on SQLite and
  8.4 on MySQL, plus a weekly scheduled run.
- `tests/Unit` holds anything decidable without a request: service math, CSV parsing, category
  matching, guidance evaluation, enum and copy agreement.
- `tests/Feature` is mostly one file per page or feature, on SQLite `:memory:` (`phpunit.xml`).
  The exceptions pin a **cross-cutting invariant** rather than a page, and are often the only
  enforcement a rule in `docs/architecture.md` has: `ModalFormTest`, `FooterTest`,
  `EmptyStateTest`, `AccountNumberHintTest`, `SecurityHeadersTest`, `DatabaseDriverTest`,
  `SqliteWriteLockTest`, `YearMemoryTest` and `MonthMemoryTest`.
- **`TestCase::setUp()` calls `withoutVite()`**, because every layout calls `@vite` and a fresh
  clone or CI has no built assets: without it every page-rendering test is a 500. A broken asset
  build still fails `release.yml`, which builds the image.
- **`TestCase::setUp()` also calls `Cache::flush()`.** `RefreshDatabase` resets the database but
  not the `array` cache, which lives for the whole process, and `GuidanceEvaluator` caches a
  snapshot keyed by user id. The next test's fresh user gets the same id, and would read the last
  test's guidance.

## MySQL

CI runs the suite against a `mysql:8.4` service on PHP 8.4 (what the image ships) to catch
dialect drift, such as decimal casts returning strings and strict mode. Real environment variables
override `phpunit.xml`'s `<env>` pins, and `DatabaseDriverTest` checks the driver against
`EXPECT_DB_DRIVER`, so a run cannot pass quietly on SQLite. To do the same locally:

```bash
docker run -d --rm --name finuoso-test-mysql --network finuoso-dev_default \
  -e MYSQL_ROOT_PASSWORD=password -e MYSQL_DATABASE=finuoso_test mysql:8.4
# wait until `docker exec finuoso-test-mysql mysqladmin ping -uroot -ppassword` answers, then:
docker compose exec -T -e DB_CONNECTION=mysql -e DB_HOST=finuoso-test-mysql -e DB_PORT=3306 \
  -e DB_DATABASE=finuoso_test -e DB_USERNAME=root -e DB_PASSWORD=password \
  -e EXPECT_DB_DRIVER=mysql app php artisan test --compact 2>&1 | sed -e 's/\x1b\[[0-9;]*m//g'
docker stop finuoso-test-mysql
```

## JavaScript

`npm test` runs vitest with jsdom (`vitest.config.js`, and its own `js` job in `tests.yml`). It is
separate from the PHP suite because it needs no PHP, database or browser, and the PHP suite
renders Blade but never runs the JavaScript Blade loads. Tests live beside their module as
`resources/js/<name>.test.js`. A test of something that is not a module goes in `tests/js/`;
today that is only `api-contract.test.js`, which checks the client API's fixtures against its
OpenAPI description (the compatibility rule in `docs/api-rules.md`).

**jsdom has no layout and lacks some browser APIs**, so a test supplies them by hand:

- `offsetParent`, `getBoundingClientRect()` and `scrollWidth` read zero or null.
  `money-cell.test.js` defines `offsetParent` in a `beforeEach`; without it `focusSibling()`
  finds nothing and the blur under test never fires.
- There is no `ResizeObserver`, which `payment-curve.js`'s `mount()` constructs, so
  `payment-curve.test.js` stubs it with `vi.stubGlobal`.
- There is no `CSS.escape`, which `modal-form.js`'s `findField()` builds every selector with, so
  `modal-form.test.js` supplies it.
- There is no `CSS.supports` either. `grid-zoom.test.js` and `sticky-head.test.js` go furthest:
  they model layout outright, with the scroller's widths in its own zoomed pixels, every rect the
  module reads, and a captured `ResizeObserver` callback to play a rotation. Both modules keep
  state at module scope and listen on `document`, so each test imports a fresh copy
  (`vi.resetModules()`) and removes the last copy's listeners, or a stale one counts every click
  twice.

## Blade

**No suite covers Blade, and `view:cache` does not lint.** The tests render only the templates
they hit, and `view:cache` compiles a malformed one without complaint, so it 500s at runtime.
After touching templates, compile them all and run PHP's linter over the output:

```bash
docker compose exec app sh -c 'php artisan view:clear >/dev/null && php artisan view:cache >/dev/null
  for f in storage/framework/views/*.php; do php -l "$f" >/dev/null || echo "BAD: $f"; done
  php artisan view:clear >/dev/null'
```

**Blade compiles component tags and directives before it strips comments.** One written in prose,
in a `{{-- --}}` block or a JS comment anywhere in a `.blade.php` file, renders for real, and an
unclosed one compiles to invalid PHP. Write component names without the angle brackets and
directive names without the `@` in every comment; the lint catches it when you forget. It bites
hardest with `@php`: a comment mentioning `@endphp` once closed an inline `@php(...)` two hundred
lines earlier. **Never mix the inline `@php(...)` and block `@php`/`@endphp` forms in one file**,
because the block pattern matches from the first inline directive to the block's end. Match the
form the file already uses.
