# Testing

## Test suites at a glance

| Suite               | What it covers                                              | Runs against              | Command                |
|---------------------|-------------------------------------------------------------|---------------------------|------------------------|
| PHPUnit `Local`     | `tests/Unit` + `tests/Feature` *(excl. `Feature/Services`)* | SQLite in-memory          | `composer test`        |
| PHPUnit `Staging`   | `tests/Feature/Services` *(excl. `Shadow`)*                   | Postgres (`cantrip_staging`) | `composer test:pgsql`  |
| PHPUnit `Postgres`  | `tests/Postgres`                                             | the throwaway Postgres (`cantrip_e2e`) | `composer test:postgres` |
| PHPUnit `Shadow`    | `tests/Feature/Services/Shadow`                              | either Postgres           | both of the above      |
| Vitest              | `resources/{app,build}/**/__tests__/*.spec.ts`               | jsdom, no server          | `npm run test`         |
| Playwright          | `tests/e2e/**/*.spec.ts`                                     | Chromium + the real app   | `npm run e2e`          |

The four PHPUnit testsuites in `phpunit.xml` are physically separate and split along DB-engine lines. Each composer script names its suites, so running the wrong command on the wrong host can't ever drop a `RefreshDatabase` test onto a live database. The shadow-table tests are a suite of their own (`Shadow`) because they belong beside both Postgres suites and PHPUnit refuses to put one file into two; they write nothing but throwaway tables.

## `composer test`

Runs the **`Local`** suite against the default SQLite in-memory driver. Fast, local, no DB setup required. Covers all unit tests and the write-heavy feature tests that use `RefreshDatabase` — those need a fresh schema each run, which is cheap on `:memory:` SQLite and catastrophic on a real database.

```bash
composer test                                         # Local suite
composer test -- --filter=DeckFinalizeServiceTest     # filtered (note the `--`)
```

## `composer test:pgsql`

Runs the **`Staging`** and **`Shadow`** suites against Postgres. Use this on staging (or any server with a populated `cantrip_staging` database) to exercise the read-only feature tests that require real Scryfall data and Postgres-only SQL (regex color-identity filters, `split_part`, `CHAR_LENGTH` ranking), plus the shadow-table tests, which work on throwaway tables. The `--testsuite=Staging,Shadow` filter is built into the composer script, so PHPUnit never even discovers the `Local` suite — `RefreshDatabase` cannot reach a live connection by accident.

```bash
# On staging
composer test:pgsql                                   # Staging suite
composer test:pgsql -- --filter=DeckServiceTest       # filtered (note the `--`)
```

**Prerequisites:**

* `DB_CONNECTION=pgsql` and `DB_DATABASE=cantrip_staging` must point at a real Postgres instance. The composer script injects these as inline shell environment variables before `php artisan test` so they beat `phpunit.xml`'s non-forced `<env>` tags — do not override them on the CLI.
* The database must contain a full Scryfall import. Run `php artisan scryfall:update` first — the Postgres-only tests assert on bedrock cards (Sol Ring, Lightning Bolt, Atraxa, Yoshimaru, etc.) that only exist after the sync.
* `phpunit.xml` must exist on the target machine (it is not `.dist`-suffixed, so an upload to staging must not exclude it).
* If you recently ran `php artisan config:cache`, clear it first with `php artisan config:clear`. The test scripts do not: Composer appends forwarded arguments such as `--filter` to every command of a script, and `config:clear` refuses them.

## `composer test:postgres`

Runs the **`Postgres`** and **`Shadow`** suites against the throwaway Postgres of `docker-compose.e2e.yml` (below): what SQLite cannot show and needs no Scryfall data — row locks, NULL ordering, session settings — plus the shadow-table tests. CI runs it in the "PHP tests on Postgres" job, through the same command.

```bash
npm run e2e:db:up                                     # once
composer test:postgres                                # Postgres + Shadow suites
composer test:postgres -- --filter=DeckCardQuantityLockTest
```

The script sets the database variables itself (`127.0.0.1:5499`, `cantrip_e2e`). The tests under `tests/Postgres` extend `PostgresTestCase`, which uses `RefreshDatabase`: the first one migrates the database fresh. The shadow tests do not migrate, so a run filtered to them alone needs a container an unfiltered run has migrated once; `ShadowTableRegistryCoverageTest` fails on an unmigrated one rather than pass with nothing to check. Do not run it while a Playwright run uses the same container — each resets the other's database.

## The end-to-end database (`docker-compose.e2e.yml`)

**This container is for the test suites only — Playwright and PHPUnit's `Postgres` suite. It is not a development database, and local development does not use it** — that still happens against staging, as described in `CLAUDE.md` under "Staging as Dev Environment".

```bash
npm run e2e:db:up      # start it and wait until it answers
npm run e2e:db:down    # stop it and discard everything in it
```

**Why a real Postgres and not SQLite.** The end-to-end suite drives the real app, and the app's deck-building core is Postgres-only: `DeckCardSearchService` and `CommandZoneService` filter colour identity with regular expressions, which SQLite cannot run at all. That is the same engine split the `Local` / `Staging` suites above already encode. An end-to-end run on SQLite could only cover the flows that avoid card search — which is most of the reason to have one.

**What the container is.** Postgres 17, matching staging and production, initialised with the ICU root locale (`--locale-provider=icu --icu-locale=und`) as their databases are, so names sort the same way.

**Two design points worth knowing before you change them:**

* **It listens on 5499 — not 5432, and on no port an ssh tunnel forwards.** Another local project's development Postgres listens on 5432, so a matching port would let a stray `DB_HOST` reach the test database or let a test run wipe a real one. Tunnels are the sharper trap: an ssh session that forwards a local port to a server's database makes **that server's own database** answer on it — an earlier version of this suite listened on such a port. A run that found something listening would believe the container was healthy and aim `migrate:fresh` down the tunnel, with only the credentials in the way. `assertIsE2EDatabase()` in `tests/e2e/support/environment.ts` is the second line of defence: it reads the server's `/etc/hostname` (the container's short id; allowed because the image makes `POSTGRES_USER` a superuser, which no real application role is) and aborts unless it matches the compose container. It is also bound to loopback, because an open Postgres on `cantrip_e2e`/`cantrip_e2e` is found by a subnet scan in seconds.
* **Its storage is `tmpfs`, with no volume.** Every run starts with `migrate:fresh`, so nothing in it is meant to outlive a run, and a persistent volume would let a half-finished run leave state the next one silently inherits. `npm run e2e:db:down` is a guaranteed reset — verified: 27 tables before, 0 after.

**Connecting to it by hand**, for poking at a failure:

```bash
docker exec -it cantrip-e2e-db-1 psql -U cantrip_e2e cantrip_e2e

# or run an artisan command against it
env DB_CONNECTION=pgsql DB_HOST=127.0.0.1 DB_PORT=5499 \
    DB_DATABASE=cantrip_e2e DB_USERNAME=cantrip_e2e DB_PASSWORD=cantrip_e2e \
    php artisan migrate --force
```

If an artisan command against it fails with a connection error that names the *wrong* database, run `php artisan config:clear` first — a cached `bootstrap/cache/config.php` beats real environment variables.

## `npm run e2e` — the Playwright suite

Drives the **real app** in a real Chromium: Laravel over the throwaway Postgres above, migrated and seeded fresh at the start of every run.

```bash
npm run e2e                       # the whole suite
npm run e2e -- --grep "Deck"      # one slice
npm run e2e -- tests/e2e/guest    # one directory
npm run e2e:ui                    # the interactive runner, for debugging a failure
npm run e2e:report                # last run's HTML report, with traces and screenshots
```

Nothing needs to be running first. `globalSetup` starts the database container if it is down, rebuilds the bundle and the icon sprite, migrates fresh and seeds — then Playwright starts the app server itself on **port 8101**.

**It exists for the questions Vitest structurally cannot answer.** jsdom has no layout, no navigation, no Inertia server and no database, so "a page really boots with its assets", "auth genuinely gates this route" and "the deck query comes back from a real regex" all live here rather than there. Anything that can be proven with a mounted component and a mocked `fetch` belongs in Vitest, which is roughly forty times faster per assertion.

**It runs in CI too, and the CI job runs `npm run e2e` and nothing else.** That is the point of the harness starting its own database, build and server: the pipeline has no setup of its own to drift out of step, and a red CI run is reproducible with one command on your machine. When it does go red, download the `playwright-report` artifact and open the trace with `npx playwright show-trace` — a CI log alone tells you very little about a browser.

### Layout

```
tests/e2e/
├── support/
│   ├── environment.ts     ports, the server environment, the DB/asset/hot-file plumbing
│   ├── globalSetup.ts     container → assets → migrate → seed, in that order
│   ├── globalTeardown.ts  puts a stashed public/hot back
│   ├── auth.setup.ts      signs in once per account, parks the sessions for the `app` project
│   ├── test.ts            the suite's `test`: Playwright's plus the Content-Security-Policy guard
│   └── actions.ts         helpers shared across specs
├── guest/                 run with NO stored session
│   ├── smoke.spec.ts         the harness itself: server, CSS, bundle, sprite, auth gate
│   ├── auth.spec.ts          login, right and wrong
│   ├── logout.spec.ts        signs in for real, signs out, checks the gate came back
│   ├── passkeys.spec.ts      a passkey's whole life on localhost, with Chromium's virtual authenticator
│   ├── register.spec.ts      a taken username, and a successful registration
│   └── public-pages.spec.ts  /about, /imprint, /privacy
└── app/                   run signed in as the seeded user
    ├── smoke.spec.ts         the parked session really belongs to the seeded account
    ├── decks.spec.ts         the deck list: format folders, colour pips, opening a deck
    ├── deck.spec.ts          command zone, categories, quick-add colour identity
    ├── deck-refresh.spec.ts  the deck page refreshes what each action changes, without a reload
    ├── deck-copies.spec.ts   finish / language / proxy of a deck card's copies: re-planning, add-all, foil pricing
    ├── deck-print.spec.ts    printable deck list: menu → page, real printings, download, print frame
    └── collection.spec.ts    stacks, container totals, filtering, container isolation
```

Guest and app specs are separated **by directory, not by clearing cookies per test**. It is the one arrangement in which a stray `storageState` cannot make an auth-gate test pass by accident — the failure mode that would leave the whole project green and worthless.

**Every test fails on a Content-Security-Policy violation.** Specs import `test` and `expect` from `support/test.ts`, never from `@playwright/test` (type imports excepted): its auto fixture collects every violation in the test's browser context and fails the test with the directive and the blocked source. The server runs with the policy **enforced** (`CSP_ENFORCE` in `environment.ts`), whatever production does, so the suite proves the app works under it; `guest/smoke.spec.ts` pins that the header is there and that Vite's script tag carries its nonce. The dev environment (`APP_ENV=local`) also has Laravel Boost inject an inline script, which passes only because it takes the request's nonce — a dev tool that injects a script without one fails every test. A live Vite dev server (`public/hot`, left in place by the harness) switches the policy off, so the smoke check fails: stop the dev server before a run.

**Writes need a lane of their own.** `fullyParallel` splits tests *within* a file as well as across files, and every worker shares one database, so a test that writes can land on a test that reads at any moment. The convention is: reads use the Atraxa deck, the one write uses the partner deck, and it adds a card **no reader searches for** — because `DeckCardSearchService` drops cards the deck already holds at the format's per-card maximum, so adding a searched-for card would make an unrelated test find nothing about half the time. If you add a mutating spec, say in a comment which readers you checked.

**A spec that writes a lot gets an account of its own.** `deck-refresh.spec.ts` writes in every one of its fourteen tests, so it signs in as a third seeded account (`E2EDeckRefreshSeeder`, called from `E2ESeeder`) with its own containers, stacks and one deck per test, and opts into that account's session with `test.use({ storageState: REFRESH_STORAGE_STATE })`. Its decks could not have been more of the main account's: the readers pin that account's collection to exact numbers, and its decks' availability badges depend on which of its stacks are free. Its deck ids are fixed and mirrored in the spec, which opens each deck by URL. `deck-copies.spec.ts` follows the same pattern with a fourth account (`E2EDeckCopiesSeeder`, `COPIES_STORAGE_STATE`): it re-plans cards and mints stacks, and reads that account's collection page back.

### Passkeys in the browser

`guest/passkeys.spec.ts` runs a passkey from the offer after a password sign-in to its removal, on an account of its own (`PASSKEY_USER`, seeded by `E2ESeeder`). Two things make it work:

* **Passkeys cannot run on `127.0.0.1`.** WebAuthn refuses an IP address as a relying party, so the spec opens the app at `PASSKEY_ORIGIN` (`http://localhost:8101`, the same server) and `serverEnv` sets `PASSKEYS_RELYING_PARTY_ID` / `PASSKEYS_ALLOWED_ORIGINS` to match. Session cookies are per host, so the spec signs in for itself and lives in the guest project. Every other spec is untouched: on `127.0.0.1` the login page's autofill request is refused by the browser, which the page treats as "no passkeys here".
* **Chromium's virtual authenticator answers passkey AUTOFILL on its own.** With a passkey held and `automaticPresenceSimulation` on, the conditional request the login page arms on load completes at once — no click, where a user would pick from the field's list. So opening `/login` *is* the autofill sign-in, and a click on "sign in with a passkey" lands on a page that is already done. To exercise the button, the spec takes autofill away first (`withoutPasskeyAutofill`, an init script answering `isConditionalMediationAvailable` with false), as on a browser without it. The same authenticator honours the **Signal API**, which is what lets the spec read through `WebAuthn.getCredentials` that the browser really forgot a removed or unknown passkey.

The design these tests hold is in [`passkeys.md`](passkeys.md).

### The fixture

`database/seeders/E2ESeeder`, **not** `DatabaseSeeder`: that one chains `DeckSeeder`, which pins every slot to a specific Scryfall printing and so needs a full `scryfall:update` behind it. `E2ESeeder` is fixed and committed — same ids, names and printings every run, because a browser test names the thing it clicks.

It seeds one verified user, a 23-card Scryfall snapshot, three containers with nine card stacks, and three decks — plus, through `E2EDeckRefreshSeeder` and `E2EDeckCopiesSeeder`, separate accounts for the refresh and copies specs (above). The main account's decks:

| Deck | Format | Identity | There to make this answerable |
| --- | --- | --- | --- |
| Atraxa Superfriends | Commander | WUBG | a single commander; four colours; Lightning Bolt is *out* of identity |
| Yoshi and Rograkh | Commander | RW | a partner pair; Counterspell is *out* of identity, Lightning Bolt is in |
| Legacy Burn | Legacy | — | a format with **no** command zone; quantities above one; a real sideboard |

The two commander decks are the reason a card-search assertion can mean something. A search that ignored `color_identity` would return Lightning Bolt in both; one that returned nothing would fail both. Neither can pass by accident.

`database/seeders/fixtures/scryfall.json` is real Scryfall data — real ids, oracle text, prices and `color_identity` strings — because the app reasons about all of it, and a hand-written approximation would be a fixture that agrees with the tests rather than with Magic. To extend it, add a card name to `database/seeders/fixtures/extract-scryfall-fixture.php` and re-run that script **on staging** (the only host with a full dataset); the script's own docblock has the commands. Nothing at test time talks to staging.

**Card images 404**, deliberately. The snapshot keeps the real `card_image_*` paths, which point into `public/card-images` — a directory a developer machine does not have. Writing placeholders there would mean writing into a directory whose meaning differs per machine (on the servers it is a symlink into shared storage). Nothing asserts on artwork yet; a spec that needs it should generate the files from `environment.ts` rather than commit them.

### Three traps worth knowing before you touch the harness

* **`public/hot` silently blanks every asset.** `npm run dev` writes the file and removes it when it exits or is interrupted, but a dev server that is killed outright or crashes leaves it behind, and while it exists `@vite` ignores the built manifest entirely. `stashStaleHotFile()` parks a *stale* marker (nothing listens on the port it names) for the duration of a run and puts it back afterwards — a live dev server is left alone, since it serves assets perfectly well. Symptom when it goes wrong: every selector times out. The PHP suites never see the file: `tests/TestCase.php` points Vite, the real instance and the fake alike, at a hot file that does not exist, so `composer test` passes while `npm run dev` runs.
* **The icon sprite is not part of the Vite build.** `npm run icons` writes `storage/app/public/sprite.svg` and `app.blade.php` inlines it; `<Icon>` renders `<use href="#name">` against it. Without it nothing errors and the markup still validates — the icons are just invisible, and every icon-only control becomes unclickable. `buildAssets()` runs both steps for this reason, and `guest/smoke.spec.ts` asserts the sprite is on the page.
* **A cached config beats real environment variables.** The whole run is configured by overriding the environment rather than editing `.env`, so a stale `bootstrap/cache/config.php` would point `migrate:fresh` at the *development* database. `resetDatabase()` runs `config:clear` first, every time.

## Adding new tests

* If the test reads real Scryfall data and never writes to the DB → put it in `tests/Feature/Services/` and self-skip on `getDriverName() !== 'pgsql'`. It will run via `composer test:pgsql` only.
* If the test uses `RefreshDatabase` (or any other write-heavy fixture) → put it elsewhere under `tests/Feature/`. It will run via `composer test` only.
* If it writes and needs Postgres to show anything (a row lock, NULL ordering, a session setting) → put it in `tests/Postgres/` and extend `PostgresTestCase`. It will run via `composer test:postgres` only. A test that needs a second connection to see its fixture cannot use the wrapping transaction: set `$connectionsToTransact = []` and empty the tables in `tearDown()` (`DeckCardQuantityLockTest`) — **only behind `$this->onThrowawayPostgres`**. PHPUnit calls `tearDown()` after a test the guard below skipped, too, so a bare `TRUNCATE` there would run against whatever real server a run without `--testsuite` reached.

On top of the testsuite split, `tests/TestCase.php::setUpTraits()` skips every test that uses `RefreshDatabase`, `DatabaseMigrations` or `DatabaseTruncation` unless the connection is in-memory SQLite or the throwaway Postgres — before the trait resets anything. The throwaway Postgres is recognised by what the server answers, not by the configuration: its database must be `cantrip_e2e` and the test must run as a superuser (the image makes `POSTGRES_USER` one; no real application role is), so neither a tunnel nor a stale cached config can pass for it (`tests/Postgres/ResetGuardTest.php`). That protects against running raw `php artisan test` (no `--testsuite` flag) on a host with a real connection configured. A skip inside a test's own `setUp()` cannot do that: it runs after `parent::setUp()`, which has already reset the database.

For the browser suite:

* Put it in `tests/e2e/` only if it needs the browser to be a browser or the app to be the app — real layout, real navigation, a real session, a real database. Anything provable with a mounted component and a mocked `fetch` is about forty times cheaper in Vitest.
* `guest/` if it must have no session, `app/` if it must have one.
* **Mutate the source and confirm the test goes red before trusting it.** Every assertion in this suite was checked that way; several looked fine and proved nothing until the fixture was chosen so the two branches disagreed.
