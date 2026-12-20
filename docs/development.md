# Development

## Running the dev environment

Development runs against staging (`https://cantrip.local`, LAN only): its PHP is the working tree, uploaded to debbie ([deployment.md](deployment.md#staging)), and a browser on the workstation loads the frontend from `npm run dev` on the workstation ([Vite dev server for staging](#vite-dev-server-for-staging)). Staging stays up between sessions.

**To test a frontend change on staging:**

1. Run `npm run dev` on the workstation.
2. Open **`https://cantrip.local/?dev-server=on`** once. Without it, staging serves the last uploaded `public/build` and a change made on the workstation does not show. The browser keeps the switch for 30 days; `?dev-server=off` turns it off.

Staging is always used this way. It works only while staging's `.env` keeps `DEV_SERVER_URL=http://localhost:5173` active: with the line missing or commented out, `?dev-server=on` changes nothing, no error shows, and every page keeps loading the uploaded `public/build` — a change made on the workstation then seems not to work. Check it before a review:

```bash
curl -sk "https://cantrip.local/?dev-server=on" | grep -o localhost:5173 | wc -l   # 2: the page loads from the dev server
```

The two are the Vite client and `main.ts`, written on one line, so count matches, not lines (`grep -c` answers 1). `0` means the line is gone from staging's `.env`; put it back (staging caches no configuration, so the next request reads it).

### `composer dev`

Runs the whole app on the workstation instead, all services in parallel (via `concurrently`):

* `php artisan serve` — Laravel dev server
* `php artisan queue:listen` — Queue worker
* `php artisan pail` — Real-time log viewer
* `npm run dev` — Vite dev server

## NPM commands

| Command | Description |
|---------|-------------|
| `npm run dev` | Vite dev server (HMR) |
| `npm run build` | Lint + type-check + Vite production build + icon processing |
| `npm run lint` | ESLint + Stylelint with auto-fix, then `i18n:check` |
| `npm run i18n:check` | Translation keys used in `resources/app` but missing from `lang/*.json` |
| `npm run format` | Prettier |
| `npm run type-check` | `vue-tsc --build` |
| `npm run icons` | Process SVG icons into sprite sheet |

### Vite dev server

Ensure `.env` has `APP_ENV=local`, `APP_DEBUG=true`, and `APP_URL` pointing to the correct host. The `public/hot` file must be present for Vite HMR to work.

### Vite dev server for staging

Staging can load its frontend from the Vite dev server on the workstation. A change to Vue, TypeScript, SCSS or `resources/app/lang` then shows in the browser at once (HMR), without a build and an upload of `public/build`. PHP, Blade, `lang/*.php`, the icon sprite and everything else under `public/` still come from staging, and still need an upload.

Staging's `.env` sets `DEV_SERVER_URL=http://localhost:5173`, and must keep it (see the check above). A browser that opens any page with `?dev-server=on` gets a cookie for 30 days, and for that browser `@vite` points at the dev server instead of `public/build` (`App\Http\Middleware\UseLocalDevServer`). The browser resolves `localhost` to its own machine, so the dev server is never reachable from the LAN, and debbie needs no port, proxy or firewall rule for it. Other browsers and devices keep the built bundle. Production ignores the setting.

1. Run `npm run dev` on the workstation. It listens on `localhost:5173` only, refuses to move to another port while that one is taken, and answers CORS for `https://cantrip.local` (`vite.config.ts`).
2. Open `https://cantrip.local/?dev-server=on`. A page served over HTTPS may load `http://localhost`, since a loopback address is not mixed content. Chrome may ask once whether cantrip.local may access other apps and services on this device: allow it.
3. From then on every staging page in that browser loads from the dev server, across browser restarts, until `?dev-server=off` switches back to the built bundle or the cookie runs out 30 days after the last `?dev-server=on`.

While the dev server is on, staging sends no Content-Security-Policy (as with `public/hot`), so a CSP violation shows only with the built bundle and in the Playwright suite. A blank page with the cookie set means the dev server is not running: start `npm run dev`, or open `?dev-server=off`.

### Production build

Ensure `.env` has `APP_ENV=production`, `APP_DEBUG=false`, and `APP_URL` pointing to the production domain. The `public/hot` file must *not* be present.

### Translation check

`npm run i18n:check` (`resources/scripts/checkTranslations.ts`) fails when the frontend uses a translation key that `lang/de.json` or `lang/en.json` does not define. vue-i18n renders a missing key as the key itself, so without this the mistake only shows up as `pages.foo.bar` in the UI. It runs as the last step of `npm run lint`, and therefore of `npm run build` and CI.

What it checks:

* the first argument of every `t()` / `$t()` / `te()` call
* every string literal starting with a top-level lang namespace (`pages.`, `form.`, `enums.` …) — catches keys handed around before they are translated, e.g. breadcrumb `labelKey`s
* keys defined in only one of the two locales
* linked messages (`@:key`) inside the lang files that point at nothing

Dynamic keys — `` `form.fields.deck_bracket_${n}` `` or `"enums.conditions." + value` — pass if they match at least one key in each locale. That proves the pattern is not dead, not that every runtime value has a key. A key built entirely from variables (`` `${prefix}${value}` ``) cannot be checked; its prefix is, wherever it is passed in. Comments, specs and Vue directive values (`:key="card.id"`) are ignored.

`npm run i18n:check -- -v` also lists the dynamic keys it resolved and the ones it skipped.

## IDE setup

I am using IntelliJ — other IDEs probably work as well; I just don't know them.

### A) Prettier

Prettier needs to run on save.

**IntelliJ:**

* `Settings` → `Languages & Frameworks` → `Javascript` → `Prettier`
* Select `Automatic Prettier configuration`
* Run for files: `**/*.{js,ts,json,vue,scss}`
* `Run on save` must be checked

### B) ESLint

ESLint should run while editing in the IDE.

**IntelliJ:**

* `Settings` → `Languages & Frameworks` → `Javascript` → `Code Quality Tools` → `ESLint`
* Select `Automatic ESLint configuration`
* Run for files: `**/*.{js,ts,html,vue}`
* `Run on eslint --fix on save` must be checked

### C) Stylelint

Stylelint should run while editing in the IDE. Doesn't work well in `.vue` files currently.

**IntelliJ:**

* `Settings` → `Languages & Frameworks` → `Style Sheets` → `Stylelint`
* Select `Enable`
* Run for files: `**/*.{scss, vue}`
* `Run on stylelint --fix on save` must be checked
