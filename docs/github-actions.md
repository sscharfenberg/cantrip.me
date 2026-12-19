# GitHub Actions workflows

Three workflows live in `.github/workflows/`: `ci.yml`, `codeql.yml` and `psalm.yml`. Nothing on GitHub touches a server — deploys are started from
the workstation, see [docs/deployment.md](deployment.md).

## Versioning

Single source of truth: **`package.json`** (`version` field). `config/app.php` reads it directly (frozen into the cached config at deploy time, so no per-request file reads). There is **no** `APP_VERSION` in `.env` — it isn't read.

To cut a release:

1. Bump `"version"` in `package.json` (e.g. `1.0.2` → `1.0.3`)
2. Commit and push to `main`, or merge the pull request
3. Deploy with `ct deploy --prod` once `main`'s CI is green

On the next deploy `php artisan config:cache` re-reads `package.json` and the new value is reflected in `config('app.version')`. Version bumps are decoupled from deploys — you can deploy without bumping (e.g. urgent bugfix that's user-invisible) and you can bump without deploying (until the next deploy).

## `ci.yml` — Continuous Integration

**Trigger:** every push to `main`, every pull request.

**Purpose:** quality gate. Runs independent jobs in parallel:

- **PHP tests** — PHPUnit against in-memory SQLite (the `Local` testsuite from `phpunit.xml`).
- **PHP tests on Postgres** — the `Postgres` and `Shadow` testsuites (`composer test:postgres`) against the throwaway Postgres of `docker-compose.e2e.yml`: row locks, NULL ordering, session settings and the shadow-table DDL.
- **Pint** — `composer pint` for PHP code style.
- **Frontend build** — ESLint, Stylelint, the translation-key check, `vue-tsc`, and a production Vite build to catch type errors and broken imports before merge.
- **Frontend tests** — the Vitest suite.
- **End-to-end tests** — the Playwright suite (`npm run e2e`), with its own Postgres, build and server.
- **Publish test badges** — refreshes the README badges; runs on `main` only and is skipped on pull requests.

CI must pass before deploying: the deploy script refuses a commit whose six required checks are not green on GitHub (see [docs/deployment.md](deployment.md#deploying-production)). Nothing in this workflow touches any server.

## `codeql.yml` — code scanning

**Trigger:** every push to `main`, every pull request, and Mondays at 04:23 UTC, so new queries reach unchanged code.

**Purpose:** CodeQL's advanced setup, one job per language: `actions` (the workflows) and `javascript-typescript` (the Vue and TypeScript frontend, the Node build scripts, the end-to-end specs), both without a build. CodeQL reads no PHP, so the Laravel backend is not analysed. Alerts appear under Security → Code scanning. The checks are not required for a merge or a deploy.

The repository's CodeQL default setup stays off, since GitHub runs only one of the two. AI Scan and agentic autofix stay off as well: they spend Code Security AI credits, even on a public repository.

## `psalm.yml` — taint analysis of the backend

**Trigger:** every push to `main`, every pull request, and Mondays at 04:41 UTC, so a Psalm or plugin update reaches unchanged code.

**Purpose:** the PHP that CodeQL cannot read. Psalm with the Laravel plugin (`psalm.xml`) follows request input through the backend into SQL, HTML, shell commands, file paths, redirects and outgoing requests. Psalm 7 reports type issues in the same run; the workflow keeps only the security findings (`Tainted…` and `WeakHash`) and uploads them to Security → Code scanning under the category `psalm`. Psalm exits with 2 whenever it reports anything, which the job accepts; any other failure fails it. The check is not required for a merge or a deploy.

`vendor/bin/psalm` runs the same analysis locally. The type issues that stood when the baseline was taken are listed in `psalm-baseline.xml` (`errorBaseline` in `psalm.xml`) and count as info, so a run prints the security findings and any type issue that is new. The security findings stay out of the baseline on purpose: their verdicts live in code scanning. `vendor/bin/psalm --update-baseline` drops the entries of issues that are fixed and adds nothing. `--set-baseline` rebuilds the file from scratch and would take the security findings in too, so strip their `Tainted…` and `WeakHash` entries from it afterwards. `--ignore-baseline` prints every issue.

## Branch rules on `main`

Two repository rulesets apply to `main` (Settings → Rules → Rulesets):

- **`main`** — `main` cannot be deleted or force-pushed, and every commit must be signed. **No bypass**, for anyone.
- **`main: required CI checks`** — a change to `main` needs six CI checks to pass: `PHP tests`, `PHP tests on Postgres`, `Pint`, `Frontend build`, `Frontend tests`, `End-to-end tests`. A pull request's merge button stays blocked until they are green. `Publish test badges` is deliberately not required, since pull requests skip it. Branches do *not* have to be up to date with `main` before merging — requiring that would force a rebase of every open Dependabot PR after each merge.

  **Repository admins may bypass this ruleset.** That keeps direct pushes to `main` possible for small changes and version bumps, and lets an admin merge a red PR — but only by ticking an explicit bypass. Dependabot and contributor PRs are fully gated.

The admin bypass lives on its own ruleset on purpose: bypass is granted per ruleset, not per rule, so adding it to `main` would have let admins skip signatures and force-push protection too.

The deploy script's CI gate names the same six checks. Renaming a CI job means changing both the ruleset and `REQUIRED_CHECKS` in `resources/scripts/cantrip-prod-deploy` (and its live copy); until then the gate refuses every deploy.

Changes that touch shared code are best done on a branch with a pull request: CI then runs *before* anything reaches `main`, so a failure never leaves `main` (and therefore the next deploy) broken.
