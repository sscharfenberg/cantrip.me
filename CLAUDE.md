# CLAUDE.md

This file provides guidance to Claude Code (claude.ai/code) when working with code in this repository.

## Project

cantrip.me — a Magic: The Gathering card collection manager. Laravel 13 + Vue 3 + Inertia.js.

## Commands

```bash
# Development
composer dev          # Parallel: artisan serve + queue:listen + pail + npm run dev

# Frontend
npm run dev           # Vite dev server
npm run build         # lint + type-check + Vite build + icon processing
npm run lint          # ESLint + Stylelint with auto-fix, then i18n:check
npm run i18n:check    # translation keys used in resources/app but missing from lang/*.json (-- -v lists dynamic keys)
npm run format        # Prettier
npm run type-check    # vue-tsc --build
npm run icons         # Process SVG icons

# End-to-end test database (NOT for local dev — see docs/testing.md)
npm run e2e:db:up            # throwaway Postgres on :5499, waits until healthy
npm run e2e:db:down          # stop it; tmpfs storage means everything is discarded

# Frontend tests (Vitest)
npm run test                 # run the whole suite once
npm run test:watch           # watch mode
npm run test:coverage        # with v8 coverage report (.ts only — see vitest.config.ts)
npm run test -- harness      # filter by file path substring
npm run test -- -t "echoes"  # filter by test name

# End-to-end tests (Playwright) — drives the real app in Chromium
npm run e2e                  # whole suite; starts the DB container + app server itself
npm run e2e -- --grep Deck   # filter by test name
npm run e2e:ui               # interactive runner
npm run e2e:report           # last run's HTML report (traces, screenshots)

# Backend
composer test                              # phpunit against SQLite (fast, local)
composer test -- --filter=DeckTest         # filtered (note the `--` separator)
composer test:pgsql                        # Staging suite against Postgres — run on staging
composer test:pgsql -- --filter=DeckTest   # filtered on staging
composer test:postgres                     # Postgres suite against the throwaway e2e Postgres (npm run e2e:db:up first)
php artisan tinker
vendor/bin/psalm                           # Psalm: types and taint analysis (CI uploads only the security findings); known type issues in psalm-baseline.xml, so a run shows new ones

# Full setup from scratch
composer setup        # composer install + .env.production + key + migrate + npm install + build
```

Requires Node 26.13+ and npm 12.2+. Node 26 bundles npm 11, so upgrade npm after installing Node (`npm install --global npm@^12.2.1`) — the `preinstall` hook (`resources/build/checkVersions.ts`, Node built-ins only, because npm 12 runs it before `npm ci` installs anything) refuses any Node or npm outside `engines`. A commit raising `engines` needs the new versions on the server first: `docs/github-actions.md` § "Raising Node or npm in `engines`".

## Architecture

**Stack:** Laravel 13 / PHP 8.4 · Vue 3 + TypeScript · Inertia.js · Vite · SCSS · Vue-i18n (de/en) · Laravel Fortify (auth + 2FA TOTP)

**How Inertia connects backend and frontend:**
- Laravel routes return `Inertia::render('Auth/Login', $props)` from controllers
- The component name maps directly to `resources/app/pages/Auth/Login.vue`
- Global shared props (csrfToken, auth, locale, features, flash) are injected in `HandleInertiaRequests.php` — no need to pass them explicitly in controllers
- Frontend navigation uses `router.visit(url)` or Inertia `<Link>` — never full-page reloads

**Frontend layout** (`resources/app/`):
- `pages/` — one Vue component per route, organized by auth state (`Auth/`, `Guest/`, `User/`)
- `components/` — reusable UI organized by type: `Form/`, `UI/`, `Layout/`, `Modal/`, `Popover/`, `Landmarks/`
- `composables/` — Vue 3 composables for stateful logic (`useLogin`, `useTwoFactorAuth`, `usePasswordEntropy`)
- `lang/` — i18n JSON files (`de.json`, `en.json`); default locale is `de`
- `styles/` — global SCSS; component styles go in `<style scoped>` inside `.vue` files

**Backend layout** (`app/`):
- `Http/Controllers/Auth/` — auth controllers (login, register, password reset, email verification)
- `Http/Controllers/User/` — authenticated user controllers (dashboard, password confirm)
- `Http/Middleware/HandleInertiaRequests.php` — defines all shared Inertia props
- `Http/Responses/` — custom Fortify response handlers
- `Models/User.php` — uses UUID primary key, `TwoFactorAuthenticatable`, locale preference
- **Accounts:** changing the email address (compared ignoring case) takes the current password and mails the old address (`EmailChangedNotification`, the new one masked; a failed send is reported, not shown). A new or changed name refuses control and invisible characters, the zero-width joiners excepted (`User::NAME_INVISIBLE_CHARACTERS`). An account that never verified an address (`first_verified_at`, which an address change keeps), unchanged for 30 days and owning nothing, is pruned nightly (`User::prunable`, `model:prune`). A guest's locale is the first language of their `Accept-Language` list the app speaks (`ConfigureLocale`). A password change or reset ends every other session, rotates `remember_token` and mails the account (`PasswordChangedNotification`; a failed send is reported). The dashboard's "Signed-in devices" lists the user's live sessions — browser string (read client-side, `utils/userAgent.ts`), IP, last activity — each named by an HMAC of its id, never the id (`UserSessions::keyOf`); signing out one device (`DELETE /user/sessions/{key}`, 404 for anything but the user's own other sessions) or every other one sits behind `password.confirm` (423, the passkey section's prompt, `PasswordConfirmModal`) and also voids every "remember me" cookie but this device's (`UserSessions::forgetRememberedDevices`, one remember token per user).
- **Passkeys** (`docs/passkeys.md`; Fortify's passkeys feature over laravel/passkeys, @simplewebauthn/browser on the client): a second way in, never a replacement — the password always keeps working, a passkey sign-in asks for no 2FA code and lands where a password sign-in does, and the only advert is the toast after a PASSWORD sign-in by an account with none (`OffersPasskey`). The login page offers passkeys in the name field's autofill (`username webauthn`) and through a button, both on ONE challenge fetched on load and held as a plain value: **both the login button and the dashboard's add reach the browser's dialog with NOTHING awaited** (Safari refuses a ceremony a round trip separates from the click, silently — the same `NotAllowedError` as a closed dialog); each registration fetch REPLACES the session's challenge, so never fetch two at once; autofill never arms while the button's ceremony runs, stops at the 2FA step and resumes on its "back". Adding and removing answer **423** until the password is confirmed (the section asks and re-runs the same action); renaming needs none; every new passkey is MAILED (`PasskeyAddedNotification` — a passkey outlives a password change and skips 2FA). The Signal API keeps password managers in step — `allAcceptedCredentials` ONLY from the reload after a removal. A passkey is bound to `APP_URL`'s host: **changing the canonical host strands every passkey** (passwords still work). PHPUnit signs with a real key (`Tests\Feature\Passkeys\SoftwareAuthenticator`); Playwright runs on `localhost` (WebAuthn refuses an IP) and Chromium's virtual authenticator answers autofill by itself — take autofill away to test the button (`docs/testing.md`).
- **Private resources answer 404:** route binding (`AppServiceProvider::bindVisible`) resolves `{deck}`, `{container}` and `{cardStack}` only for their owner or while public (a stack through its container), on every route — no 403 confirms that another user's private resource exists. What a non-owner may do with a public one is each request's `authorize()`.

**Database:** Postgres 17 (ICU root locale). Session, queue, and cache all use the `database` driver. Text compares exactly, so what must ignore case does so explicitly: `users.name`/`email` are `citext`, and text a user typed is compared through `FoldedSearch` — `whereContains` (`unaccent(…) ILIKE`, `%`, `_` and `\` matched literally) for search boxes, `whereEqualsIgnoringCase` for values stored in a fixed case (`number:` → collector numbers such as `S3`), `whereInIgnoringCaseAndAccents` as a pre-filter for names matched in PHP. Card names compare on the normalized `searchable_name` (a printing's flavor name on `default_cards.searchable_flavor_name`); deck categories from an import match ignoring case and accents in PHP (`DeckCardWriter`). Postgres-only schema needs live in the `adapt_schema_to_postgres` migration (a no-op on SQLite). Postgres creates no index for a foreign key, so every FK column gets an explicit `->index()` (or leads a composite index); `ForeignKeyIndexTest` fails on one without.

**Card search tokens:** every card search box (Add Cards, Quick Add, the command-zone pickers, the collection and container tables, the `CardSearch` boxes (Add cards to collection, card images, art crops), the welcome lookup, the list import's line search) reads one grammar, `CardSearchParser`: name words plus Scryfall-style tokens — `t:`, `o:`, `mv`/`cmc`, `r:`, `c:`, `id:` (`filters`), `set:`/`s:`/`e:` and `cn:`/`number:`, a leading `-` negating any of them. A token meaningless in a box is ignored there (`set:` and `cn:` in the command-zone pickers and the list import's line search, which pick a card whatever its printing); an empty or unreadable value drops the token. `CardSearchFilters::apply` turns `filters` into subqueries on the card's own tables keyed by an oracle-id column, so one method serves every box whatever its query is rooted at. `r:`, `set:` and `cn:` judge a printing: the row's own where the query lists printings or stacks, otherwise one printing of the card that matches them all (`CardSearchFilters::of` adds `set:` / `cn:` to the filters; `set:mh2 r:mythic` is a mythic MH2 printing, `-r:common` keeps a card with an uncommon printing), and the printing a card box shows or adds — Quick Add's newest or free one, the lookup's first — is one of those; `applyPrinting` narrows a printing search's second phase. `t:` and `o:` compare through `FoldedSearch::whereContainsIndexed`, which matches `cantrip_fold(column)` — an immutable `lower(unaccent(…))` — so the pg_trgm GIN indexes on `oracle_cards.type_line` and `oracle_card_faces.oracle_text` serve them (`FoldedSearchTest` asserts the plan uses them); a colour token is one grouped subquery, never one per colour, and reads a split, flip, adventure or prepare card's colours from its halves' mana costs — Scryfall keeps those on the card, and the importer stores face colours only (`ScryfallCardLayout::DOUBLE_FACED` are the layouts whose faces carry them; a single face without colours is devoid, never read from its cost). The shadow swap pairs those expression indexes like any other. The (i) inside each box (`SearchTokensField` wrapping the input, `SearchTokensHelp`) lists the tokens; a new token goes into the parser, `CardSearchFilters` and that list.

**Flavor names** (`default_cards.flavor_name`): the name some printings carry beside the card's own — Secret Lair's "Mermaid's Pendant" is Wedding Ring. A double-faced printing's faces join with ` // `, a face without one showing its own name. `scryfall:default_cards` stores it with its folded twin `searchable_flavor_name` (`CardNameNormalizer`). Every search box finds a card by any of its printings' flavor names (`OracleNameSearch`, ranked like the card's own name), the boxes that list printings put the printing whose flavor name holds the query first, Quick Add adds such a card as a printing carrying the flavor name, its row naming it (`flavor_name`), and the welcome lookup pictures it by one (`OracleNameSearch::flavorPrintings`, where the printing tokens let one through), the command-zone pickers name that printing (`printing_id`, its `flavor_name` shown on the row) and a pick saves the card on it (`command_zone_printings`, oracle id → printing id, which every command-zone save takes — `CommandZonePrinting`; a card that stays keeps its row), and the collection and container tables match the column itself. The deck list import reads a flavor name, whole or by its front face, as the printing that carries it (`DeckListResolver`; the review notes it as `flavor_name`), and the CSV imports match one within the row's set (`ImportPrintings`); a card that has the name itself always wins over a flavor name. The hover preview (`CardImagePreview`'s `flavorName`) and the card details modal show it.

**Deck card references (dual-ID pattern):**
Every `deck_cards` row stores two card references:
- `oracle_card_id` — logical card identity for rules enforcement (singleton, color identity, legality)
- `default_card_id` — specific printing for display (card image), auto-picked as newest printing at creation: newest by set release date, undated sets last (`Set::newestFirst()` — Postgres sorts NULL first in a descending order, so every `released_at DESC` says `NULLS LAST`)
- **There is no `commanders` table** and no `decks.companion_*` columns. Commanders, partners, signature spells and companions are ordinary `deck_cards` rows: `zone` (`App\Enums\DeckZone` — main/side/maybe/command/companion) places the row, and the nullable `role` (`App\Enums\DeckCardRole` — commander/partner/signature_spell/partner_signature_spell/companion) tags the special slot. `unique(deck_id, role)` makes a second commander (or partner, signature spell, companion) impossible at the schema level; UNIQUE permits multiple NULLs, so ordinary mainboard rows are unaffected.
- **Partner Oathbreakers:** an Oathbreaker with a partner ability ("Partner with Rowan Kenrith", plain Partner) shares the command zone with a second planeswalker it pairs with (`partner` row), and each Oathbreaker has its own signature spell inside its own colour identity (`signature_spell` for the first, `partner_signature_spell` for the partner; `DeckCardRole::oathbreakerRole()` names a spell's Oathbreaker) — four command-zone cards, all among the 60. The deck's identity is both Oathbreakers', never a spell's. Command-zone rows are listed commander, its spell, partner, its spell (`DeckCardRole::commandZoneOrder()` / `commandZoneOrderSql()` — the deck page, print view, CSV export and `Deck::commanders()`). The Oathbreaker picker lists the partners at once (`GET /api/oathbreaker?partner_of=…`, judged by the rule a save uses), then asks a spell for each Oathbreaker filtered to its own `ci`; the list import pre-fills all four and deals two pasted spells out so that each Oathbreaker gets one it can take (`DeckListResolver::signatureSpells`).
- Because the printing lives in the same row, changing a commander's printing is a `default_card_id` update (its claimed copies follow, see Lifecycle guards).
- `CommandZoneService` (not `CommanderService`) owns all command zone search and validation logic
- Every endpoint that saves a command zone (create, edit, the deck page's change, the list import) holds the picks to what the picker can offer (`App\Rules\CommandZonePick`): a partner that pairs and comes from the command zone's pool (the partner step never searches with Rule 0), a planeswalker Oathbreaker, a partner Oathbreaker that is a planeswalker pairing by the partner keywords, each signature spell inside its own Oathbreaker's colours, and a partner's signature spell only beside a partner (required with one). The edit form checks them only when the command zone changes, so a deck saved with an older pick keeps saving its other fields. `DeckValidator` judges the spells in a deck the same way, each by its own Oathbreaker, and flags a commander and partner that do not pair (`partner_does_not_pair`). The commander's own legality is not checked — the picker's Rule 0 box offers any card — and `DeckValidator` reports it instead.
- A Doctor's companion and a Time Lord Doctor pair whichever is picked first: a companion picked first gets the Doctors as its partner step (`time_lord_doctor` filter, `resolveCompanionType()` → `doctor`), and the list import keeps the pasted order.
- Pauper Commander's command zone has a pool of its own: an uncommon creature, Vehicle or Spacecraft, legendary or not, judged by the format's bans and its printings (`FormatProfile::commanderRarity()`, `CommandZoneService::inCommandZonePool()`); Scryfall's `paupercommander` legality describes only the rest of the deck (`app/Formats/README.md`).

**Deck ↔ collection integration (modes A/B/C):**
Each deck-owner pair resolves to one of three modes that drive UI gating and data shape on the deck show page:
- **Mode A — silent.** Per-card badges, "Assign physical copy", "add all cards to collection", claim flow are all hidden.
- **Mode B — implicit tracking.** Coverage is *inferred* from `decks.container_id` (the deck's deckbox): cards in that container count as covered, others as elsewhere/missing. Silent at the badge layer if the deck has no `container_id` set.
- **Mode C — explicit tracking.** Per-card badges render (`collection_status`: `{state, claimed, quantity, deck_name}`). A row's own claims decide first — claims of any printing, counted like `DeckCard::openCopies()`: `claimed_for_this_deck` when they cover every copy, `partially_claimed` ("1 of 4", blue) when they cover some. A row nothing is claimed for reads `available` / `claimed_by_other_deck` / `in_other_deckbox` (the copy lies in another deck's deckbox, the same implicit hold availability counts; the tooltip names that deck) / `wrong_printing` / `not_owned`. The "Assign physical copy" picker (`assignable-stacks`) greys out a stack claimed for another deck card (`claim`) or lying in another deck's deckbox (`in_deckbox_of`); this deck's own deckbox holds nothing back.
- Mode is chosen explicitly by the user via the deck-header collection-mode popover (PATCH `/decks/{deck}/collection-mode`); nothing infers it from pivot rows or stack count.
- Global master switch `User.collection_integration_enabled` overrides every deck to effective mode A while off — the per-deck `collection_mode` column is preserved so flipping the switch back on restores prior choices. The deck-header badge is hidden entirely while the switch is off.
- Writes that claim stacks need the switch on: "Assign physical copy" and BulkClaim need mode C as well, "Add all to collection" switches the deck to C itself (`AddAllToCollectionRequest`, `UpdateDeckCardAssignedStacksRequest`, `BulkClaimRequest`). Freeing claims (Unclaim, clearing an assignment) and setting the mode stay allowed in every mode. Assigning refuses a stack in another deck's deckbox, as availability counts it held.
- **Deck state outranks mode for per-card badges.** A deck in state `planned` ships `collection_availability` per row instead of the mode-B/C badge, whatever mode it is in — a planned deck asks "can my collection cover this?", not "which stack backs this?". `built` and `archived` decks ship the mode badges, and availability for their maybeboard rows. Exactly one of `collection_status` / `collection_implicit_status` / `collection_availability` is ever non-null on a row. Availability is owner-only and still obeys the master switch. The deck-header collection-mode badge (and its picker popover) is hidden on planned decks too — the stored mode is untouched and the picker returns once the deck is finished. The deck-state badge carries the legend for whichever set is rendering (`DeckState.vue`'s `explain` prop).
- Availability counts a stack as free unless another deck holds it: a `deck_card_card_stack` pivot row to another deck (explicit), or the stack sitting in a container that is another deck's `decks.container_id` (implicit — any deck, whatever its mode). Green needs `exact >= quantity` of the row's own printing; orange means something is free but not that; red means nothing of the oracle card is free.

**Finish, language and proxy of a deck card's copies — "one owner at a time" (`DeckCardCopiesService`):**
- `deck_cards.finish` / `language` / `proxy` are the **plan** for the copies no stack claims ("I want this one foil, German"). A **claimed** copy is a fact: the deck shows its card stack's values, live. Nothing is ever synced between the two; the deck card's columns are never read for a claimed copy, but stay filled (NOT NULL) because they are the plan for the unclaimed remainder of a partly claimed row and what the row falls back to when a claim ends. Per copy, not per row: one row can show both.
- Data moves only at two hand-offs: a stack **minted** from a deck card takes its plan ("Add all to collection", BulkClaim "bought new", Buy unclaimed — via `DeckCard::planAttributes()`), and a deck card whose new claims cover every copy, all of its printing and agreeing, **adopts** their values (`adoptClaimedValues`, called by BulkClaim and "Assign physical copy"). The migration `fit_finishes_to_printings` fits a stack's or deck card's finish its printing lacks to the printing's first finish, in both tables (idempotent, a no-op where nothing is wrong).
- `DeckCard::booted()` guarantees every writer two things: a new row is English and not a proxy, and the finish exists for the printing (`Finish::fitTo` — the asked-for finish when the printing has it, else nonfoil → foil → etched). That covers foil-only printings (Atraxa C16) and printing switches onto a printing without the planned finish. Only Eloquent saves get it — a query-builder `update()` of `default_card_id` bypasses it.
- The values never affect coverage, availability, status badges or Quick Add's printing preference: a nonfoil copy covers a foil plan.
- Deck worth (`DeckWorthService`) prices each copy by its owner through `ContainerService::unitPriceSql` (the collection's rule): claimed copies at their stack's finish price, the rest at the plan's, proxies at 0.
- The deck page ships `copies` per row (commanders and companion too): one group per claimed stack, then the unclaimed remainder; claims only for the owner with the master switch on, everyone else sees the plan. `DeckCardCopiesBadge` renders them (foil `star`, etched `texture`, proxy `print`, non-English flag). "Edit copies" in all three card menus (`DeckCardCopiesModal`, `GET`/`PATCH /api/decks/{deck}/cards/{deckCard}/copies`) lists the groups — one per claimed stack (with its container and the other decks claiming it), then the plan — and edits the one picked where its values live. A **stack** group (`stack_id`) edits the collection's cards through `editClaimedStack` — finish, language, proxy and condition; fewer than all of its copies split off via `splitStack` into a stack that keeps every claim of the original, on this deck and others, and an edited stack folds into a twin that is now the same cards with the same claims; only while the master switch is on, only for the user's own stack claimed for this card, in any tracking mode (as Unclaim). The **plan** group re-plans N of the unclaimed copies: all of them update the row, fewer split off into a row of their own, and an unclaimed row identical to an unclaimed sibling folds back into it (values equal to the plan are a no-op; the row is re-read under a lock). While the master switch is off the dialog, like the page, treats every copy as planned, and a row whose claims are hidden is re-planned whole only (`splittable: false`) so no split moves copies away from them. `moveZone` merges only rows with the same plan and returns `merged_ids` plus both rows' `copies`, so the page drops exactly the rows the server absorbed; a row dragged to another zone or group (`PATCH …/category`) merges the same way into the oldest row of the same card, printing, plan, zone and category there, claims included, and the page reloads; `split` copies the plan (read before the first entry re-fits it). The assign flows reload `deck` too — a claim reprices the copy at its stack's finish.
- Plans travel through imports and exports: the deck list parser reads `*F*` / `*E*` (a command-zone line's marker reaches the commander through `command_zone_finishes`), the CSV export has `Finish`/`Language`/`Proxy` columns (the cantrip mapper reads them back, Archidekt's optional `Finish`/`Language` columns too), and the Unclaimed page's shopping list names each row's plan.

**Service-of-record map:**
- `DeckCollectionStatusService` — read-side: resolves `effectiveMode`, ships `statusForDeck` (mode C), `implicitStatusForDeck` (mode B) or `availabilityForDeck` (planned decks, any mode) to the controller. `freeCopiesForOracles($deck, $oracleIds)` exposes the same free/held partition `availabilityForDeck` uses (`oracle id → printing id → free copies`, **newest printing first**) for callers outside the deck page; it honours the master switch itself, where `availabilityForDeck` relies on its controller's gate. `deckboxesOfOtherDecks($userId, $deckId)` is the implicit hold every reader shares (container id → the deck whose deckbox it is, the excepted deck left out): the free/held partition, `statusForDeck` and the picker's `assignable-stacks`; `constrainToFreePrintings` holds the same rule as a subquery.
- **Add Cards → "only show printings available in your collection"** (a switch in `CardAddModal`, hidden while the master switch is off, default off): `only_available=1` on the printings endpoint applies `DeckCollectionStatusService::constrainToFreePrintings` — the **SQL twin** of `partitionCopies`' PHP rule, applied before the LIMIT so a narrowed search still fills a page. The rule therefore exists twice; `FreePrintingsConstraintTest::the_sql_filter_and_the_php_rule_agree` pins both to one stated answer on one fixture, so change one and that test fails.
- **Quick Add printing choice:** `DeckCardSearchService::searchOracleCardsForDeck` prefers the printing the deck has most copies of free in the collection (ties go to the newest, which the newest-first map order gives for free), and falls back to the newest printing when nothing is free or the master switch is off. `preferredPrintingId` is public because the search path orders by `CHAR_LENGTH` and is therefore Postgres-only, so the preference rule is tested as a pure function instead.
- `DeckCollectionModeService` — write-side: single `setMode($deck, $mode)` method handles every transition. C → B/A cascade-deletes the deck's `deck_card_card_stack` pivot rows in the same transaction as the column write; other transitions are pure column writes. No-op when already in the requested mode.
- `DeckCardAssignmentService` — single-stack replace on a deck card (per-card "Assign physical copy" picker). Atomic detach + oversize-split via `CardStackService::splitStack` + attach.
- `CardStackClaimService` — collection-side: `bulkClaimsForStacks` for the "Reserved for [deck]" badges, `unclaimAll` for the row-actions / edit-form unclaim button.
- `CardStackService::ownedAmountsFor(?User, array $printingIds)` — collection-side read: copies of each given printing in that user's collection: the real cards **per finish** and the proxies apart (`{nonfoil, foil, etched, proxy}`, every key present, 0 where none — a proxy counts as a proxy whatever its finish), keyed by `default_card_id`; the panel shows one number — every copy, proxies included — and its tooltip a line per finish owned plus one for the proxies, the same in words for screen readers. The panel's collector number reads `#269` — the star is the foil mark. It is the single gate for the `CardFaceImage` panel ownership badge: empty map for a guest, empty while the master switch is off, and printings the user owns none of are absent rather than 0. Every payload producer that ships a `DefaultCardImage` (card search, deck card search, deck printings, deck tokens, card-stack edit, both preview endpoints) calls it and ships `owned => $map[$id] ?? null`.
- `DeckFinalizeService` — persists submissions from the BulkClaim page (`/decks/{deck}/bulk-claim`, mode C, owner-only). Writes pivot rows, swaps `deck_cards.default_card_id` when the user picks an alternate printing, auto-splits deck cards on partial coverage, mints stacks for "bought new" rows, and sets `decks.container_id` when one was picked. Deck state transitions (planned/built/archived) are decoupled and go through `/decks/{deck}/state`, not this service.

**Deck list import** (`/decks/import-list`): paste a list from any site → `DeckListParser` (pure, one forgiving line grammar, fixtures in `tests/Fixtures/deck-lists/`; real exports of each site and app, decks and collections, in `tests/Fixtures/exports/`) (maybeboard sections and categories — `Maybeboard`, `Considering`, `Vielleicht` — fill the `maybe` zone; a blank line after command-zone or companion cards returns to the main deck, as ManaBox writes it; token cards and Archidekt's other `{noDeck}` categories are skipped, their copies counted apart for the review; MTGA's `About` block skipped silently) → `DeckListResolver` (exact normalized-name match, Quick Add's printing preference via `DeckCollectionStatusService::freeCopiesForUser`, availability via the shared `availabilityFor`, command zone pre-filled with `CommandZoneService`'s eligibility helpers — from the command-zone lines, or where there are none, from the first lines of a list that opens with cards, the way Moxfield's "Copy Plain Text" and Deckbox's text export name the commander, kept only when the cards used are exactly the lines the list opens with; where nothing fills it, `commander_suggestions` names the deck's own cards that could lead it in exactly its colours — the identity of every card listed — alone or as a pair that pairs, which the review offers as badges filling the command zone, `suggestedCommanders`) → client-side review (a command-zone card picked there that takes its copy from a pasted line gets that line's printing and finish, `commandZonePrintings`) → `DeckListImportService` creates the deck. Confirm validates with `DeckCreationRules` (shared with `POST /decks/add`) and writes through `DeckCardWriter` (shared with the CSV import). The CSV import (`DeckCsvImportService`) imports a row whose role the deck's format has no slot for — a command-zone card outside the commander formats, a signature spell outside Oathbreaker, a companion in Oathbreaker — as a main-deck card and lists it (`moved_rows`); a row whose slot another card already holds (a third commander, a second companion) is skipped as `slot_taken`. The collection CSV import puts every row into the container picked on the form; without a pick, a cantrip.me file's rows return to the containers its `Container ID` column names, where they are the user's. The command-zone display + picker button is `Components/Deck/CommandZoneField.vue`, shared with the create-deck form.

**Import files** (`/collection/import`, `/decks/import`): the page shows only a drop zone (`FileUpload`, `.csv` or `.txt`) until the file is up; its steps (`ProgressSteps`) show the upload's bar, a spinner while the server reads the file, then the import. The upload endpoints (`…/import/upload`, `UploadImportFileRequest`) refuse binary content, read Windows-1252 as such (`ImportFile::normalize`), keep the file on the `tmp` disk for this session (`TempUploads` — only names the session holds are ever read, claimed or moved) and name what they recognised: the source whose required headers the file has, the most specific one winning and a tie naming none (`ImportSource::detect`, `DeckImportSource::detect`, `ImportFile::bestMatch`); for decks also the kind — a deck list (lines mostly starting with a quantity, then a space or a tab and the rest of the line, `ImportFile::isDeckList`), else a table (`ImportFile::isTable`), else any text the list parser reads cards from, as a paste; a list is held to the paste's limits. A table no deck source reads but with a count and a card name column — the deck exports of Deckbox, Delver Lens and Dragon Shield, which mark no commander reliably — is stored as the deck list it amounts to and goes through the review with its command zone picker (`DeckTableList`: every section under its header, the main deck under `Deck` too, so its first row is never read as the commander; the printing as `(SET) number` where a Scryfall id or set and number find it — an `Edition` tried as a code, then as a set name — `*F*`/`*E*`, sections from a section column or Delver Lens's `Is Commander?`, a category column handed on as `[Category]` for the parser to place); the answer names the app (`app`) and, for a Deckbox export without its optional Scryfall ID column, a hint (`hint`) — and the format the file suggests (a signature spell, an `Oathbreaker` or `Signature Spell` header → Oathbreaker; a commander, or a list of exactly 100 main-deck cards → Commander: `DeckCsvImportService::suggestFormat`, `DeckListParser::suggestedFormat`). The fields follow, preselected; an unrecognised table asks for its source. Tables may be comma-, semicolon- or tab-separated (Delver Lens), below an Excel `sep=,` line (Dragon Shield) or placeholder line (`ImportFile::readHeader`). Besides cantrip.me, Moxfield and Archidekt, the collection import reads the card-scanner apps ManaBox, Delver Lens, Dragon Shield and Deckbox (`AppExportMapper`: columns by name, only count and card required; their binders and folders are not imported); their words for language, condition and finish go through `ImportValues`, and a value no mapper reads is imported as English, without a condition or nonfoil and listed in the report (`adjusted_rows`), not skipped. Both CSV imports find a printing through `ImportPrintings`: a known Scryfall id, else set (code, or name for Delver Lens and where a code names no set) and collector number — if that printing carries the row's name, its front face counting — else the printing of that name in the same set (Deckbox drops variant letters and numbers some sets its own way). An import answers with the report page's address (`ImportReports`, cached per user and kind until the next import, so a reload shows it again); a deck list file goes through the list import's review instead (`POST /api/decks/import-list/parse` with `filename`, `useDeckListParse`). The paste page and the deck file page link to each other. Instead of a file, the deck import loads a public deck from its address on a deck-building site (`POST /decks/import/address`, throttled per user): `DeckAddress` recognises Archidekt, Deckbox, ManaBox, MTGGoldfish, MTGTop8 and Scryfall by host and path and builds the site's own export address from the deck's id — the address typed is never requested — and refuses Moxfield, TappedOut, Deckstats and AetherHub (`DeckSite::readable()`: Moxfield grants no site with a deck builder access, which the refusal says, the others answer no server) with the export to use; `DeckSiteReader` fetches the export (`cantrip.deck_sites.user_agent`, the `Accept` each site wants — Scryfall refuses a request without one, Deckbox one asking for JSON — no redirect followed, 15 s, 8 MB) and writes it as a deck list (`DeckTableList::write`, the printing by Scryfall id; an Archidekt card outside the deck as its text export writes it, `[Category{noDeck}]`, so the parser places or skips it alike), stored and answered like an uploaded list, with `site` and the deck's `name`. The sites' answers are fixtures in `tests/Fixtures/exports/<site>/address-*`. The public import help (`/help/import`, `ImportHelp`; linked from each import page — to the section about the source it recognised — and from the report pages) says what each import reads, how to export each app's file, the deck list format and what becomes of a card that does not come through; its column tables come from the mappers' `readColumns()` (header → what it becomes), which `ImportColumnsTest` holds to what `mapRow()` reads, on the real exports, and to a description under `pages.help.import.fields` — a new column goes there too.

**Maybeboard** (`zone = maybe`, `DeckZone::isPartOfTheDeck()` false, `DeckCard::partOfTheDeck()` scope): a scratch pile beside the deck, no part of it. No copy limit, legality or colour-identity rule judges it (`DeckValidator`), and it counts toward no other row's limit — adding or "+" there is never refused, while a copy taken out of it ("Move 1 to mainboard", a drag, a drop on "Create group") joins the deck under the format's limits (`DeckCardService::addCopyRefusal`, shared with adding a card and "+"). Card count, stats and Karsten, highlight, tokens, deck colours, worth and the bracket leave it out. It holds no claims: maybeboard rows carry `collection_availability` in every deck state, judged against copies no deck holds — this one's claims and deckbox included — "Assign physical copy", BulkClaim, "Add all to collection", the Unclaimed page and the import's `Card Stack ID` skip them, and a claimed copy moved into it frees its claim like "−" (the 409 freed-copies question; a claimed row dragged there is refused — the card menu asks — unless the master switch hides its claims, which the drag then frees in place). The deck page shows it as one group after the sideboard, its cards framed by a dashed border that hangs off its headline (`--maybe` in `_text-group.scss` / `_image-group.scss`, `DeckGroupHeadline`'s `joined`); its cards join no custom group. Add Cards has an "Add to the maybeboard" switch; the list import, the CSV import and export and the print view carry it.

**Duplicating a deck** (`POST /decks/{deck}/duplicate`, the deck actions menu; the owner, or anyone signed in on a public deck): `DeckDuplicateService` copies settings, hero printing, custom groups and every row with its role, zone, group, printing and plan, the command zone unchecked. Claims and the deckbox stay with the original; the copy is planned and private, and keeps the collection mode only when the owner copies their own deck.

**Deck history** (`deck_card_events`, `DeckHistoryService`; the deck page's "History" collapsible below the statistics, owner only, archived decks too): every change to a deck's cards, by day. `RecordDeckHistory` (web middleware) takes a snapshot of each deck a non-GET request may change — the route's `{deck}` when it is the user's own, and on the collection routes that can free claims or take copies out of decks (`COLLECTION_ROUTES`) the user's decks claiming the stacks the request names (its card stack, the stacks picked, the container's, or the whole collection's) — before and after the request, and `DeckHistoryDiff` compares them card by card, never row by row, so every write path is in whichever way it writes (Eloquent or a bulk query, merges, splits, cascades): copies added or removed per zone, moved between zones, switched to another printing, re-planned (finish, language, proxy — a claimed copy's its card stack's, as the deck page shows them, so editing a claimed stack counts too), moved between groups within a zone, claimed or freed (only where the claimed stacks changed), and command-zone slots changing hands (whose own add/remove in the command zone or companion slot is not told twice). Each watched deck is locked (`Cache::lock`, oldest id first, `LOCK_WAIT_SECONDS`) from the first snapshot until its batch is written, so two requests on one deck are told one after the other; a precognitive request is left alone. One request is one batch; a lone +/− joins the deck's newest entry when that is a lone +/− of the same card and zone at most `BURST_MINUTES` old, and one that nets nothing goes. A route that makes decks (`CREATES`: the form, both imports, duplicating) gives each deck it made — collected from `Deck`'s `created` event (`NewDecks`), not by comparing the user's decks — one entry saying how and with how many cards (the maybeboard not counted). While the owner's master switch is off, a snapshot counts no claims and every copy as planned, and no claims entry shows. Entries name the card as it was then and keep no key into the Scryfall tables; the snapshot and the writing never fail a request (`report()`). `GET /api/decks/{deck}/history?before=<entry id>` (404 for anyone but the owner, public deck or not) pages it newest first; the collapsible (`DeckHistorySection`) loads it the first time it opens and shows each change as one frame, its entries in the order it wrote them, the sixth on behind a button.

**Public deck API** (`GET /api/v1/decks/{id}`; `docs/api.md`, and for visitors `/help/api`, linked from the footer): a public deck as JSON for other sites, stateless and the same for every caller — `PublicDeckController` looks the deck up itself, not through `bindVisible`, so a private deck answers 404 even to its owner. `PublicDeckResource` sends the deck's fields, the command zone by role and the main, side and maybe lists, each card by Scryfall oracle and card (printing) id with its planned finish, proxy flag and category; nothing about the owner or their collection, no images, no legality. `PublicApiResponse` adds `Access-Control-Allow-Origin: *`, a body-hash ETag (304 on `If-None-Match`), `Cache-Control: public, no-cache` and `X-Robots-Tag: noindex`; the `public-api` limiter allows `AppServiceProvider::PUBLIC_API_PER_MINUTE` requests per address; `bootstrap/app.php` renders every error under `/api/v1` as JSON, an HTTP error (404, 405, 429) as its reason alone under `message` — on staging too, never a debug trace; every 404 for a deck gives one reason (`PublicDeckController::NOT_FOUND`). A field change goes into the resource, `docs/api.md` (`PublicDeckApiTest` compares their fields) and the help page, without breaking v1: a breaking change is `/api/v2`.

**EDHREC** (links and popularity only): EDHREC has no API, and its terms allow personal, non-commercial use only and forbid automated requests to the site, so nothing reads edhrec.com, `json.edhrec.com` included. Its data reaches the app through Scryfall's oracle bulk: `oracle_cards.edhrec_rank` (Scryfall's `edhrec_rank`, a positive whole number or null) and `edhrec_uri` (`related_uris.edhrec`, kept only when it is an `https://edhrec.com/` address — `OracleCardsService::edhrecRank()` / `edhrecUri()`). The card details modal shows the rank and links the card on EDHREC beside Scryfall. Commander decks link the commander's page (`utils/edhrec.ts`, `EDHREC_FORMATS`: `/commanders/<slug>`, a pair as both slugs joined in the pasted order — EDHREC redirects to its own) from the deck actions menu and each commander's card menu, with EDHREC's logo (`edhrec` icon); other formats get no link, EDHREC having no pages for them. Every card search ranks by the rank within its name tiers (`OracleNameSearch::applyNameRanking`): exact, prefix and first-word matches stay tiers, inside each the most played card first, then shorter names; an unranked card after every ranked one (`NULLS LAST`); a search by tokens alone lists the most played first. Searches rooted at printings rank each by its card's rank (`OracleNameSearch::PRINTING_RANK`).

**Combos** (`GET /api/decks/{deck}/combos`, `DeckCombosService`; the deck page's "Combos" collapsible, `DeckCombosSection`, for anyone who may see the deck, in every format): the combos Commander Spellbook (`CommanderSpellbookClient`, its open `find-my-combos` API) finds in a deck, and those it is one card short of. What plays is sent — commander and partner as the command zone, the main deck, signature spells and the companion as the rest, never the sideboard or maybeboard; nothing about the owner. Up to `MAX_PAGES` pages of `PAGE_SIZE` are read (`more` says when Commander Spellbook knows more), each answer is cached a day per deck list (`CACHE_SECONDS`, keyed by the list sent, so any change asks again), a failure is never cached and answers 503 (`decks.combos.unavailable`), and the route has a limiter of its own (`deck-combos`, `AppServiceProvider::DECK_COMBOS_PER_MINUTE` per user, a guest per address — an unnamed `throttle:n,m` shares one counter per user with every other unnamed one); a 429 says so apart from Commander Spellbook failing. The section asks when it first opens and again when the cards that play change (DeckPage's `comboListKey`): while open, after `RELOAD_DELAY_MS` of quiet, else on the next opening. The client sends a User-Agent naming the app (`cantrip.commander_spellbook.user_agent`), follows no redirect and computes each page's offset itself, never following the answer's `next`. A combo keeps its cards, the requirements Commander Spellbook describes as text (shown as tiles among the cards), what it produces (its utility features `HU`/`PU` left out) and a link to its page; a combo one card short only when every missing card is one the app knows and legal in the deck's format. A card is the app's by Commander Spellbook's oracle id, else by its exact name — a card's, never a token's or art card's (`OracleCardLookupService::NON_CARD_LAYOUTS`). Each card is pictured by the deck's printing, a missing one by the printing an add would use — Quick Add's rule (`DeckCardSearchService::preferredPrintingId`) for the owner, the newest printing for anyone else, so a visitor learns nothing of the collection. The owner of a deck that is not archived adds a missing card to the main deck from the combo (`POST /api/decks/{deck}/cards`, the format's limits applying as everywhere). The section's head names Commander Spellbook with its logo, and its body opens with the credit and link back the API asks for; its texts are English only. The two lists are tabs, each only while it has combos, the one-card-short list growing by twenty as its end scrolls into view.

**Set completion** (`/collection/sets`, `/collection/sets/{code}`, `SetCompletionService`): every paper set the user owns a card of — token, promo and other child sets each on their own; digital sets, memorabilia and a set's digital printings left out — with how many of its cards they own, in any finish or language, proxies not counted. Two views, chosen on the page and kept in localStorage (`useSetCompletionView`): the **main set**, the set's regular cards (`default_cards.main_set`), each collector number one slot its letter variants share, and the **master set**, every paper printing. Scryfall names no main set — its `printed_size` is missing for most sets and counts only a Commander product's new cards — so `scryfall:default_cards` works it out once the bulk is in (`MainSetResolver`): the numbers 1 to the printed size where it describes the set (not a Commander set, and at least half the set's regular cards), otherwise every printing that is no promo, oversized card, booster-fun or foil treatment (`VARIANT_PROMO_TYPES`, every `…foil`), borderless or showcase-like frame (`VARIANT_FRAMES`; basic lands excepted from those two) and, in a set sold in boosters, lies in them. A set without a main set — promo and masterpiece sets — counts its master set in the main set view (`set` null), badged "Master set" in the list. The main set view lists only sets with a card of their main set (`setsInView`): a set the user owns only special versions of shows in the master set view only. The slot (`MainSetResolver::slotOf`: a collector number's leading digits, the whole number where it starts otherwise or holds a hyphen, as The List's `2XM-1`) is read in SQL for the list too (`SetCompletionService::slotSql`, per driver) — change both together. The list searches code and name (`filterSets`, every word, ignoring case and accents; the query outlives a visit to a set's page), links each whole row to its set's page and is ordered from a dropdown, kept in localStorage, by unique cards owned (the default), completion, release date, name or value — what the user's copies of the set are worth, priced like the collection (`ContainerService::unitPriceSql`, proxies 0) and shown in each row. A set's page shows its completion large (`SetCompletionProgress`), all cards, only the missing or only the collected ones (owned, proxies not counted), badges the missing, turns a double-faced card with the card previews' turn button (`SetPrintingImage`), downloads the missing cards as a card list (`…/missing?view=set|master`, `1 Name (CODE) number`) and links to the add page with the set picked (`/collection/add?set=code`).

**Lifecycle guards:** a claimed stack cannot change container — `UpdateCardStackRequest` and `MoveSelectedCardStacksRequest` 422 with `collection.errors.cannot_move_claimed_stack`. The intended UX is: user lands on the stack edit page from the 422, sees the "Reserved for [deck]" badge, clicks "Unclaim" inline, retries the move. Pivot rows cascade-delete on either deck deletion or stack deletion (DB FKs). The collection and container tables' row actions unclaim through a dialog that can, in the same transaction, move the freed stack (`move_to`: one of the user's container ids, or `unsorted`; nothing = stays put) and take its copies out of the claiming decks (`remove_from_decks`, off by default: each claiming deck card loses up to the stack's amount, deleted at 0 — `CardStackClaimService::removeClaimedCopiesFromDecks`). Unclaimed stacks also get the deck page's −/+ buttons (claimed ones don't — their amount is the deck's business): `useCardStackAmount` shows each click at once and sends the burst's net change to `PATCH /api/collection/cardstack/{id}/amount`; − on the last card opens the delete confirmation instead. The deck page's card menu has the deck-side twin: "Unclaim" (shown while the row's `claimed_stacks` — owner-only, master switch on — is non-empty) calls `DELETE /api/decks/{deck}/cards/{deckCard}/claims`, which frees only that deck card's claims and can, in the same transaction, move the freed stacks (`move_to`, the picker preselected with their current container; validated by the shared `MovesFreedStacks` trait) and remove the card from the deck (`remove_from_deck`) — `CardStackClaimService::unclaimDeckCard`; freed stacks no other deck claims fold into an unclaimed twin where they land. Taking copies out of a deck ("−", "Remove") frees the claims the deck card no longer needs (`CardStackClaimService::releaseClaimedCopies`): unclaimed copies leave first, then the newest claim; a stack bigger than what is freed splits (the split-off part keeps other decks' claims), and freed stacks fold into an unclaimed twin where they land. When copies that become free — not those of a stack another deck card claims too — lie in the deck's `container_id`, the endpoint answers **409** (`freed_copies_need_a_place`, count, container) until the request names a `move_to` — `useDeckCardActions` asks with `DeckCardFreedCopiesModal` (Unsorted or any container but the deckbox) and resends; cancelling keeps the copies. With the master switch off nothing is asked and freed copies stay put. "Switch printing" (deck card, commander and companion menus — `CardStackClaimService::switchPrinting`) takes the card's claimed stacks of the old printing along: finish fitted to the new printing, folded into a claimed twin; a stack that was already another printing stays, a stack another deck claims too changes for that deck as well, and with the master switch off the collection is left alone. Claims follow their copies everywhere else too: a copy moved to another zone takes its claim along once every copy of the row is claimed (`CardStackClaimService::moveClaimedCopy`; rows the move consolidates hand theirs to the survivor, `moveClaims`, and the response carries both rows' `claimed_stacks`); "split printing" shares the claims out by printing (`followSplit`: each stack to its own printing's row first, the rest to rows with room, old-printing copies reprinted while the master switch is on). Changing the command zone keeps the row of every card that stays (printing, plan, claims — `DeckService::setCommandZone`), setting the same companion again is a no-op, and a commander, partner or companion that leaves frees its claims, asking first like "Remove" (`CardStackClaimService::freedCopiesNeedingAPlace`): the JSON endpoints answer 409 with the cards' `name` and the page asks through `useFreedCopiesQuestion` + `DeckCardFreedCopiesModal`; the deck edit form gets a `move_to` validation error and shows the picker inline. Collection side, a claimed stack's amount is locked like its container (the edit form shows it read-only, `PATCH …/amount` 422s), `addToCollection` and the collection CSV import never merge into a claimed stack, and mass move leaves claimed stacks where they are and says how many stayed. BulkClaim, "I just bought" and "Add all to collection" cover only a card's open copies (`DeckCard::openCopies()`; BulkClaim lists each row sized to them, with the claimed count beside it) and keep a claimed card's printing; bought copies landing on an unpicked twin are split back off. The deck CSV import re-attaches a `Card Stack ID` only when the stack is the owner's, unclaimed, of the row's printing and still fits its quantity (`DeckCardWriter::claim`).

## Key Conventions

**Versioning:**
- Single source of truth: `package.json#version`. `config/app.php` reads it directly (`json_decode(file_get_contents(base_path('package.json')))->version`) — frozen into `bootstrap/cache/config.php` by `php artisan config:cache` at deploy time, so no per-request reads.
- **No** `APP_VERSION` in `.env` — it isn't consumed anywhere.
- Release flow: merge or push to `main` → `ct deploy --prod` from the workstation once `main`'s CI is green (the server-side `cantrip-prod-deploy` refuses a commit whose required checks are not green). No tags involved. Deploys in `docs/deployment.md`, CI in `docs/github-actions.md`.
- **A version bump or release (a `package.json` version change, a `[chore]: release X` commit) only when the owner asks for that specifically.** "Commit", "push" or "deploy to prod" never include one, however user-visible the change.

**Forms and API calls:**
- Form submission uses `fetch()` with JSON (not Inertia form helpers or traditional HTML forms) for flows that need fine-grained control (e.g. 2FA challenge)
- Validation errors come back as 422 with `{ errors: { field: [messages] } }`; map to flat `Record<string, string>` in composables
- Fortify password confirmation gate returns **423** when the session confirmation has expired
- **WAF:** production runs ModSecurity with the OWASP Core Rule Set, which false-positives on free text (card names in every language, deck lists, descriptions, passwords). Every request field carrying user free text must be on the server's WAF exclusion list; a new one without it gets users 403s. A 403 on a route whose `authorize()` passes is the WAF, not the app. Refusals that look like a visitor's (session cookie, more than the scanner file-name rules, a client that did not probe for file names) are reported daily to cantrip's alert channels (ntfy, mail) through the server-wide `waf-report` (`docs/deployment.md` § WAF); no fail2ban jail bans on them.
- **CSP:** `App\Http\Middleware\ContentSecurityPolicy` (global) sends the policy on every response: everything `'self'`, `script-src` plus a per-request nonce (`Vite::useCspNonce()`; no inline script ships), inline styles allowed (error pages, the 2FA code input — a nonce in `style-src` would void `'unsafe-inline'`), `img-src` plus `blob:` (the QR code PNG). Enforced; `CSP_ENFORCE=false` (`cantrip.csp.enforce`) makes it report-only. Browsers report violations (`report-uri`, and `report-to` with a `Reporting-Endpoints` header) to `POST /api/csp-report` — stateless, throttled, always 204 — and `CspReportService` logs them to the `csp` channel (`ct logs --csp`): directive, blocked source, page path with ids masked, no query string, no IP; reports about extensions or another host are dropped. The WAF lets that path's report content types through (`docs/deployment.md`). No policy while Vite's dev server runs or on the debug exception page. **A new external source (script, style, image, font, request) or an inline `<script>` without `Vite::cspNonce()` is blocked** — extend the policy deliberately; card images are local, so no Scryfall host is allowed.

**Composables:**
- Shared reactive state is declared _outside_ the composable function (module-level `ref`s) so all consumers share the same instance — see `useTwoFactorAuth.ts`
- Return type exported as a named type (e.g. `UseTwoFactorAuthReturn`)

**Deck card views:**
- `pages/Deck/Cards/CardViewText.vue` and `pages/Deck/Cards/CardViewImage.vue` render the same deck cards in two layouts; the user picks per-deck. They are sibling views, not a hierarchy.
- When changing one, always check whether the change applies to the other and keep them in sync (props, classes that the rest of the app targets, integration with shared composables like `useRecentlyAdded`, etc.). Asymmetry is fine when intentional (e.g. drag-drop only in text view) — but make it deliberate, not accidental.

**Styling:**
- BEM naming: `.block__element--modifier`
- CSS property order is enforced by Stylelint (display → dimensions → visual → text → animation)
- SCSS abstracts (mixins, variables) live in `styles/abstracts/` and are aliased as `Abstracts`

**Imports:**
- Path aliases: `Components/`, `Composables/`, `Assets/`, `Abstracts/`, `@` (→ `resources/app`)
- ESLint enforces sorted import groups: builtin → external → internal (aliased) → parent → sibling
- Use type-only imports (`import type`) where no runtime value is needed

**i18n:**
- All user-visible strings go in `resources/app/lang/de.json` and `resources/app/lang/en.json`
- Keys mirror the component hierarchy: `pages.dashboard.two-factor.recovery_codes.show`
- Use `$t('key')` in templates; `useI18n()` in composables
- Server-side texts live in `lang/{de,en}/*.php`. `lang/de/validation.php` carries a German default for every rule the framework ships (English comes from the framework itself), so a rule without a custom message never reaches a German user in English; `ValidationTranslationsTest` fails when a Laravel upgrade adds a rule without one. A field the user can get an error on needs a German name under `attributes` (a list entry under its wildcard key, `rows.*.quantity`); a field named like another with custom messages (`name` is the username's) brings its own `messages()`.

**Icons:**
- SVG icons live in `resources/app/assets/icons/`; processed via `npm run icons`
- Rendered via `<Icon name="key" :size="3" />`

**Testing:**

Four testsuites are configured in `phpunit.xml`, driven by three composer scripts. They split along DB-engine lines:

- **`composer test`** runs the **`Local`** suite against in-memory SQLite. Covers `tests/Unit` + `tests/Feature` *excluding* `tests/Feature/Services`. Fast, no DB setup, write-heavy fixtures via `RefreshDatabase` are safe because the SQLite in-memory connection migrates once per process and wraps each test in a transaction.
- **`composer test:pgsql`** runs the **`Staging`** and **`Shadow`** suites against Postgres. Covers `tests/Feature/Services` only — read-only tests that exercise regex color-identity filtering and assert on real Scryfall data, plus the shadow-table tests on throwaway tables (`tests/Feature/Services/Shadow`, the `Shadow` suite: PHPUnit refuses one file in two suites). Must run on a host with `DB_CONNECTION=pgsql`, `DB_DATABASE=cantrip_staging`, and a populated Scryfall dataset. In practice: only runs on staging.
- **`composer test:postgres`** runs the **`Postgres`** and **`Shadow`** suites against the throwaway Postgres of `docker-compose.e2e.yml` (`npm run e2e:db:up` first; CI's "PHP tests on Postgres" job runs the same command). Covers `tests/Postgres` — write tests of what only Postgres shows (the deck-card row lock, NULL ordering in the most-valuable tile, `scryfall:update` restoring `synchronous_commit` after a failed step, the reset guard itself), extending `PostgresTestCase` (`RefreshDatabase`) — plus the shadow-table tests from `tests/Feature/Services/Shadow`. The script sets the database variables itself.
- Pass PHPUnit flags after `--`: `composer test:pgsql -- --filter=DeckServiceTest`
- See `README.md` § "Backend commands" for detailed notes on the prerequisites.

**⚠️ Why the suites are physically split, not just gated by skips.** `RefreshDatabase` runs `migrate:fresh` on any non-`:memory:` connection — dropping every table including the Scryfall dataset and live user/deck data. The `--testsuite=Staging` filter on `test:pgsql` ensures PHPUnit literally never discovers the `RefreshDatabase` tests, so they cannot reach a live connection. If someone runs PHPUnit without a `--testsuite` flag anyway, `tests/TestCase.php::setUpTraits()` skips every test using `RefreshDatabase`, `DatabaseMigrations` or `DatabaseTruncation` unless the connection is in-memory SQLite or the throwaway Postgres — before the trait resets anything. The throwaway Postgres is recognised by the server's own answer, not the config: database `cantrip_e2e` and a superuser role, which no real application role is. The per-test `getDriverName() !== 'sqlite'` skips inside `setUp()` run after `parent::setUp()`, i.e. after the reset, so they are not the guard.

When adding new tests:
- If the test reads real Scryfall data and never writes → put it in `tests/Feature/Services/` and self-skip on `getDriverName() !== 'pgsql'`.
- If the test uses `RefreshDatabase` (or any other write-heavy fixture) → put it elsewhere under `tests/Feature/`; `tests/TestCase.php` keeps it off any real database.
- If it writes and needs Postgres to show anything → put it in `tests/Postgres/` and extend `PostgresTestCase` (`docs/testing.md` § "Adding new tests").

**Frontend testing (Vitest):**

- Specs live in `__tests__/` folders **next to the code they cover** (`resources/app/utils/__tests__/colorIdentity.spec.ts`), named `*.spec.ts`. `tests/` at the repo root stays PHP-only. The Node scripts the install and the build run are covered the same way (`resources/build/__tests__/checkVersions.spec.ts`); `vitest.config.ts#include` globs both trees.
- `vitest.config.ts` is deliberately separate from `vite.config.ts` — the build config's `laravel-vite-plugin`, image optimizer and devtools plugins are all wrong under test. What must not drift between the two (the alias map) lives in `resources/build/aliases.ts` and is imported by both; the Vue compiler options are mirrored by hand. Adding an alias means touching `resources/build/aliases.ts` **and** `tsconfig.json#compilerOptions.paths`.
- No test globals: import `describe`/`it`/`expect`/`vi` from `"vitest"` explicitly, so ESLint and `tsconfig.json` need no test-specific config.
- `resources/app/test/setup.ts` runs before every spec file. It patches the jsdom gaps this app trips over — the two observer APIs, `Element.scrollIntoView`, `Document.elementFromPoint`, `matchMedia`, `AnimationEvent`, the `<dialog>` and popover methods, and an in-memory `localStorage`/`sessionStorage` (Node 26 ships a *disabled* `localStorage` global that shadows jsdom's) — and installs the Vue Test Utils defaults: a fresh i18n instance per test, a `v-tooltip` stub, `enableAutoUnmount`, and a reset of the Inertia doubles.
- **A spec that never touches the DOM declares `// @vitest-environment node` on its first line.** Building a jsdom per file is the single most expensive thing the suite does — about 0.47s each, well over half of total run time — and the 17 pure-logic specs under `utils/__tests__/` and the non-mounting ones under `composables/__tests__/` were paying it for a `document` they never read. Skipping it takes those files from 1.25s to 0.4s and the whole suite from 5.3s to 4.5s, with per-file isolation completely untouched. `setup.ts` is shared by both environments and guards its prototype patches behind `hasDom`, so a node-env spec loads it without tripping over `Element is not defined`. Add the docblock to a new pure-function spec; **delete it** the moment the spec mounts a component or reads `document` — the failure is a loud `document is not defined`, not a silent pass. It is deliberately a per-file docblock rather than a glob in `vitest.config.ts`: the environment is then visible in the file that depends on it, and a new spec dropped into `utils/__tests__/` gets a DOM by default instead of silently inheriting the wrong environment.
- i18n defaults to **key echo** — with no messages registered `$t("pages.login.title")` renders the key itself, so specs assert on keys and rewording `lang/de.json` can't turn tests red. When a test is *about* translated output — anything interpolating a value needs this, or the interpolation goes unverified — call `setTestMessages({ de: {...} })` from `resources/app/test/i18n.ts`. Do **not** pass a second `createTestI18n()` through `global: { plugins: [...] }`: Vue Test Utils appends to `config.global.plugins`, so vue-i18n installs twice and logs seven "already registered" warnings per mount.
- `resources/app/test/__tests__/harness.spec.ts` covers the harness itself. If it fails, fix the infrastructure before reading any other failure.

The shared test kit in `resources/app/test/`:

| Module | Use it for |
| --- | --- |
| `i18n.ts` | Key echo by default. `setTestMessages({ de: {...} })` registers real messages on the instance the test already has; `setTestLocale("en")` switches locale. `createTestI18n()` is for `withSetup`, which builds its own app. |
| `inertia.ts` | Doubles for `usePage`, `router`, `Head`, `Link`, `Form`, `useForm`. `setPageProps({...})` sets the shared props, `setPageUrl("/decks")` the page's `url`; `routerMock` / `formMocks` are the assertion surface. `pageProps`, the URL and the form doubles are **reactive**, because the real ones are. |
| `http.ts` | `installFetchMock()` — a `fetch` double returning real `Response` objects. Routes match a whole path (a query string may follow), newest registration wins, and `hang()` models abort semantics. |
| `observers.ts` | Controllable `IntersectionObserver` / `ResizeObserver`; `resizeObservers.at(-1).trigger({ inlineSize })` drives the callback. `trigger()` throws on a disconnected or unobserved instance rather than firing into the void. |
| `withSetup.ts` | Run a composable inside a component instance (needed for `provide`/`inject` and lifecycle hooks). Auto-unmounted after each test. |
| `factories/deckCard.ts` | `makeDeckCard` / `makeCommander` / `makeCompanion` / `makeCategory`. |
| `factories/deckList.ts` | Deck list import: `makeDeckListCard` / `makeDeckListLine` / `makeCommanderResult` / `makeParseResult` / `commanderRules`. |

Conventions worth keeping:

- Any spec touching `@inertiajs/vue3` needs `vi.mock("@inertiajs/vue3", async () => (await import("@/test/inertia.ts")).inertiaModuleMock());` at the top. The mock replaces the module wholesale, so a missing export is an import-time crash.
- Components rendered through `Modal.vue` **teleport into `<body>`** — assert through `document`, not through the wrapper.
- After a submit that fires a request, `await flushPromises()`; `trigger()` only awaits Vue's render queue.
- **Choose fixtures where the branches disagree.** A spec whose `it.each` cases all map to the same result passes against a deliberately broken implementation. Mutate the source and confirm the suite goes red before trusting a new test.

**End-to-end testing (Playwright):**

- Specs live under `tests/e2e/`, split `guest/` (no session) and `app/` (signed in). **By directory, not by clearing cookies per test** — it is the only arrangement in which a stray `storageState` cannot make an auth-gate test pass by accident.
- **Import `test`/`expect` from `tests/e2e/support/test.ts`, never from `@playwright/test`** (type imports excepted): its auto fixture fails any test with a Content-Security-Policy violation, and the e2e server enforces the policy (`CSP_ENFORCE`).
- `npm run e2e` needs nothing running first: global setup starts the `docker-compose.e2e.yml` Postgres if it is down, rebuilds the bundle **and the icon sprite**, migrates fresh and seeds; Playwright then starts `artisan serve` on port 8101.
- The fixture is `database/seeders/E2ESeeder` — fixed ids, fixed names, fixed timestamps, no factories. `DatabaseSeeder` is unusable here: `DeckSeeder` pins printings by `(set code, collector number)` and so needs a full `scryfall:update`.
- Specs that write share one database with every reader. `deck-refresh.spec.ts` (partial reloads after each deck-page action) therefore runs as its own account, seeded by `E2EDeckRefreshSeeder` with one deck per test; reuse that pattern rather than adding stacks or decks to the main account, whose collection the readers pin to exact numbers.
- **Belongs here only if Vitest structurally cannot answer it** — real layout, real navigation, real database, real CSP. Anything provable with a mounted component and a mocked `fetch` is forty times cheaper in Vitest.
- The three traps that cost the most to diagnose — a stale `public/hot` blanking every asset, a missing icon sprite making every icon-only control unclickable, and a cached config beating the environment overrides — are handled in `tests/e2e/support/environment.ts` and explained in `docs/testing.md`.
- Runs in CI *and* locally. The CI job runs `npm run e2e` and nothing else — the harness starts its own database, build and server, so there is no second setup to keep in step and a red run reproduces with one local command. On failure CI keeps the trace as an artifact; open it with `npx playwright show-trace`.

**Scryfall data sync** (background commands, not part of normal dev):
- `php artisan scryfall:update` orchestrates the full sync via the shadow-table flow (see "Shadow-table architecture" below).
- Flow inside `scryfall:update`: `cleanup leftover shadows → createLike all shadow tables → bulk → sets → symbols → oracle → oracle-tags → translations → default_cards → rulings → images → resolve-paths → validate FK orphans → validate row counts → read deck alerts → capture FKs → analyze shadows → one transaction: drop FKs → validate schema → swap (rename, drop retired, restore index names) → re-add FKs → superseded-image cleanup and image-orphan dry scan → store deck alerts → cache`. Bulk runs first so `bulk_data__shadow` populates the URIs that oracle/default_cards/rulings/translations then read. A bulk type missing from it fails the step that needs it (`BulkdataService::downloadUri()` throws) instead of leaving that step's tables empty.
- Each sub-command takes `--target=live|shadow` (default `live`; any other value is refused before a query, `ReadsScryfallTarget`); `UpdateEverything` invokes them with `--target=shadow`. `scryfall:sets`, `scryfall:oracle` and `scryfall:default_cards` refuse `live` before contacting Scryfall (`ScryfallService::refuseLiveImport()`): Postgres will not truncate a table an FK points at, and `TRUNCATE … CASCADE` would empty the user tables.
- **Bulk format: gzipped JSON Lines.** Scryfall serves each bulk as `.jsonl.gz` (`content-type: application/gzip`) — one card/ruling object per line. Scryfall publishes no plain `.json` array files (404), and its `/bulk-data` catalog names each file's size `compressed_size` and its URL `jsonl_download_uri`. `bulk_data.size` therefore holds the *compressed* size — Scryfall publishes no uncompressed one — and `bulk_data.download_uri` holds `jsonl_download_uri`. `BulkdataService` validates the expected field set up front, so a renamed field fails with a named error instead of an `Undefined array key` fatal.
- Bulk files (~475 MB gzipped total per run — `all_cards` ~372 MB + `default_cards` 73 MB + `oracle_cards` 23 MB + `rulings` 5 MB) are streamed directly from Scryfall via `ScryfallService::streamJsonl()` — the single reader all four bulk imports share. It inflates chunk-by-chunk with `inflate_add()` and decodes one line at a time, so peak memory stays in the tens of MB. No on-disk caching in any environment; every run re-fetches. A download that ends early is **resumed** where it stopped: the reader reopens it at once with `Range` + `If-Range` (the first response's strong ETag, else its Last-Modified) and keeps feeding the same inflate context, so no row is handed over twice and the CRC32 still covers the whole file. What is plausibly transient — no connection, a 429 or 5xx, a connection that ends before any data, on the first open as on a resume — is tried again after 5/15/30/60 s; the fifth such attempt in a row gives up, and any data arriving starts the count over. Every other answer aborts the step at once: a 4xx, a 200 on a resume (Scryfall replaced the file), a `Content-Range` that starts elsewhere or names another file size, no validator to resume against, or every byte arrived and the gzip stream is still incomplete. The run summary counts the extra connections ("Bulk downloads — reconnects"). Every bulk read opens its source through `ScryfallService::openBulkSource()`, which `ScryfallServiceStreamTest` overrides with a scripted CDN.
- **Why the reader inflates by hand instead of using `compress.zlib://`:** completeness. The wrapper reads a truncated gzip as a clean EOF, so a connection dropped exactly on a line boundary would import a partial dataset and report success — the one failure mode the shadow-table flow exists to prevent. Inflating manually lets us require `ZLIB_STREAM_END`, which zlib only reports after validating gzip's trailing CRC32 and length over the whole payload. An undecodable line aborts too. Both are covered by `ScryfallServiceStreamTest`.
- `scryfall:default_cards` does a single-pass walk of the bulk file, inserting `default_cards` rows as it goes and buffering `all_parts` printing-pair edges (with the related card's display name) in memory. The relations buffer is flushed once at end-of-walk in 5 000-row chunks, and then each set's main set is marked (`MainSetResolver`, which keeps every printing as a short string — about 20 MB; see Set completion). There is no separate `scryfall:relations` command. Edges are keyed at the printing layer (not oracle) so the deck view can show the *matching* token printing for the deck's chosen card printing — see `App\Enums\Scryfall\ScryfallRelatedComponent` for the four edge types (token, meld_part, meld_result, combo_piece).
- **Orphan re-targeting in `default_card_relations`:** Scryfall's `all_parts` emits ~2 000 edges per bulk where `id` references a printing not in default_cards (foreign-language UUID, excluded layout, etc.). `flushRelationsBuffer()` rewrites orphan edges to point at a valid printing of the same card, picked by `RelationRetargeter` from the related card's name and `all_parts` type line, then the source card's set or token set (`t` + code) — and pointing at that card's printing in the source's set or token set when there is one; a name with no single card behind it after that (21 Spirit token oracles, 8 Dragon ones) is dropped rather than pointed at an arbitrary token. The shadow build has no FKs to refuse such an edge, so the rewrite is explicit. Surfaced in the import output as `re-targeted N orphan default_card_relations edges to default printings of the same oracle.`
- `scryfall:rulings` is its own command (after `default_cards`). Pre-loads existing `oracle_cards.id` into a memory hash and silently skips rulings whose `oracle_id` doesn't match a known card (tokens, etc.). Bulk-inserts in 500-row batches via `Ruling::insert()`. The `source` column is enum-cast to `App\Enums\Scryfall\ScryfallRulingSource` (`wotc` | `scryfall`); unknown sources are also skipped via `tryFrom`. Used by the card preview modal to render rulings sorted by `published_at` descending (newest first).
- `oracle_cards` carries a `produced_mana` column (concatenated single letters: WUBRGC) populated from Scryfall's top-level `produced_mana` array — it's an oracle-level property aggregated across faces, NOT a per-face property, even for transform/MDFC cards where only one face produces mana (verified against Bitterblossom / Bala Ged Recovery / Westvale Abbey). Surfaced in the card preview modal as a "Produces" row via the existing `<mana-cost>` component.
- `scryfall:oracle-tags` is a one-stop sync for every `otag:` → `oracle_cards` column mapping. Strategy classes under `app/Services/Scryfall/OracleTagSyncs/` describe each mapping; the orchestrator (`OracleTagsService`) handles the paginated search, the ≥1s inter-request pacing (held across pages AND across multiple syncs in the same run), and the clear-then-apply transaction. A sync that fails, finds nothing or classifies nothing keeps the previous values — in a shadow build it copies them over from live, since the freshly imported shadow column starts out cleared, and alerts (`ScryfallFailureAlert::warn()`) — and the run summary lists it under "Oracle tags — kept from the previous run". A sync that does not expect unclassifiable cards (every one but `LandSearchPatternOracleTagSync`, see `expectsUnclassified()`) and leaves some of its cards without a value writes the rest and, in a shadow build, alerts too, naming them. Three strategies today: `BooleanOracleTagSync` (`mass-land-denial` → `oracle_cards.mld`, drives the bracket auto-suggest hint), `FetchPatternOracleTagSync` (`fetchland` → `oracle_cards.fetch_pattern`, drives deck-aware fetchland resolution) and `LandSearchPatternOracleTagSync` (non-land `tutor-land` → `oracle_cards.land_search_pattern`, narrowed by overriding `query()`). Add a new tag by appending one more strategy to the orchestrator's constructor.
- **Commander Brackets.** Game Changers come from Scryfall's `game_changer`; Wizards' Permanent Fast Mana category, which Scryfall does not mark, is a hand-kept list (`OracleCard::PERMANENT_FAST_MANA`, `isPermanentFastMana()`), and `scryfall:update` warns after the oracle step when a listed card is no Game Changer in the build or a Game Changer is new against live (`GameChangerListCheck`). `BracketSuggestionService` suggests the lowest bracket a deck's main deck, command zone and companion allow — mass land denial 5, more than six Game Changers 5, more than three fast-mana ones 5, any fast mana or more than three Game Changers 4, any Game Changer 3 — on the edit form and in the deck header's bracket picker (`BracketBadge`, `PATCH /decks/{deck}/bracket`, owner-only, not on an archived deck). `/help/brackets` (`HelpController::brackets`) explains the brackets with the same limits and lists; each Game Changer there previews on hover and opens the card detail modal, pictured by its first printing (`FirstPrintingService`).
- **Deck alerts** (`DeckAlertService`, `deck_alerts`): what a night's data changes under a **built** deck — a card of its main deck, sideboard, command zone or companion banned in the deck's format, unbanned there (banned before, legal or restricted now: a ban that turns "not legal" as a format rotates or is renamed tells nothing), or joining or leaving the Game Changer list where the format uses it (`DeckAlertKind`; a build that marks no Game Changer while live does raises none of those). `scryfall:update` reads the changes live against the build after the row-count check (`pendingChanges`) and stores them only after the swap (`record`, one timestamp per run; a deck or card gone by then is left out, and a new change replaces one on the same axis still showing); both steps are housekeeping — a failure alerts (`warn`) and the run carries on. The decks page lists them by deck and the deck page shows its own to the owner (`DeckAlertsBox`; beside a Game Changer change, the bracket the cards now suggest when it is above the deck's), each dismissable alone (`DELETE /api/deck-alerts/{deckAlert}`, anyone but the deck's owner gets the 404 a missing alert gets) or all those shown at once (`DELETE /api/deck-alerts` with their `ids`, so an alert stored since the page loaded stays). An alert shows while its card is still in one of those zones of a built deck in the alert's format; `deck_alerts.oracle_card_id` has no foreign key, so an alert never stops a swap. Owners who turn on the dashboard's mail setting (`users.deck_alert_mails`, off by default) and confirmed their address get one mail per run listing every deck (`DeckAlertsNotification`) — only where `cantrip.deck_alerts.mail` is on (`DECK_ALERT_MAILS`), production by default, so staging's nightly update sends none. `model:prune` deletes alerts dismissed 30 days ago and any 180 days old.
- `oracle_cards.fetch_pattern` stores the **kind** of fetch (deck-independent), not the colors it produces — those are resolved per deck on the frontend by walking the deck's other lands and unioning their `produced_mana`. Format: `basic` (any basic), `basic:<WUBRG>` (basic of specific types — Panoramas), `typed:<WUBRG>` (typed land basic-or-not — Onslaught/Mirage fetches; "a land card with a basic land type" is `typed:WUBRG` — Potential Horizon), `any` (Urza's Cave). Without it, fetchlands would show 0 produced mana in the deck-stats donut and Karsten "have" calculation since Scryfall omits them from `produced_mana`.
- `oracle_cards.land_search_pattern` is the same grammar for **non-land** cards that fetch a land (Three Visits → `typed:G`, Cultivate → `basic`), resolved by the same `fetchlandResolver.ts`. Lands stay on `fetch_pattern` (curated `otag:fetchland`); the wider `tutor-land` tag would misfile Ghost Quarter and Flagstones of Trokair. A search only counts when it ends onto the battlefield or in hand (a land that is exiled, put on top of the library or milled stays null; a search of "your library and/or graveyard" counts like any other). Only the five basic land types are expressible, so a list naming another type ("a Mountain or Cave card") yields its basic types' colours only, and the sync's ~40 unclassifiable cards are logged at info via `expectsUnclassified()`.
- **Deck-stats Karsten "have" is weighted** by Karsten's own counting rules (`resources/app/utils/karstenSources.ts`, quoting the 2022 article): lands and fetchlands 1, spell/land MDFCs (`is_mdfc_land`, shipped by the deck controller via `OracleCard::isModalLand()`) 1, mana creatures ½ from MV+1, mana rocks ¾ from MV+1, Treasure/Gold makers ¼ from MV+1, two-mana land ramp ¾ from MV 3, three-mana-plus ramp ¼ from MV+1 and ½ from MV+2, rituals 0. Which of dork/rock/Treasure/none a non-land producer is comes from `mana_source` (`OracleCard::manaSource()`, reading the reminder-stripped front face): Scryfall's `produced_mana` also covers Treasure makers (Smothering Tithe) and flip cards (Search for Azcanta), which have no mana ability of their own. Because the weights are gated by the *demanding* spell's mana value, each Karsten row is priced for one spell and names that card and its mana value. A spell's pips are those of the faces its mana value belongs to (`karstenFaces`): both halves of a split card (`is_split`, shipped per deck row), the front face of every other layout — Valki is priced at `{1}{B}`, not with Tibalt's `{5}{R}{R}`; the donut's rings count every face. Without a pick that is the **automatic** spell, chosen per deck by the section's "Automatic spell" dropdown (`AutomaticSpell`): `hardest` (default — largest need − have, ties to the larger need), `easiest` (labelled "most sources to spare": smallest need − have, ties to the smaller need — usually a late spell, since a one-drop needs its color on turn 1 with only lands to help) or `cheapest` (lowest mana value, ties to the smaller need, i.e. fewer pips). **Command Zone check:** above that dropdown, each command-zone card (commanders, partners, Oathbreakers and their signature spells) gets one line saying whether the deck can cast it on curve (`karstenCommandZone`): every requirement the card makes (`requirementsOf` — per color with the gold +1, gold combined, hybrid combined; the same function feeds the rows) priced at its own mana value, the verdict "on curve" only when all are met; picks and the automatic spell play no part. A card without colored pips (Rograkh's `{0}`) is still listed, as "needs no colored mana" — leaving it out made a partner look forgotten. There is deliberately no "Commander" automatic-spell option: it would price a gold commander's single-color rows by Karsten's easy per-color half while the hard half sits in its multicolor row, which `hardest` already shows. The Karsten tables count the **main deck, command zone and companion** only: sideboard cards are no sources (fetches resolve against main-deck lands only) and never the automatic spell, but can still be picked. **Picking a spell (#174):** the row's spell is a button (`DeckStatsSpellLink`) opening `DeckStatsSpellPickerModal`, which lists the row's candidate cards grouped like the text view (`useDeckSections` + `useResponsiveColumns`, styling from the global `_text-group.scss` / `_card.scss` partials). A pick is stored per deck in localStorage (`useManaSourcePicks`, row key `"W"` or a combo like `"WU"` → oracle id; the automatic choice under its own key), fed to `useDeckStats` as `picks`, and ignored once the card no longer demands the row. "Reset to automatic spells" (shown while any row is picked) clears them all. Every pick (automatic included) sets `DeckHighlight.spellSources` (`{ colors, mv }`): only cards that count toward that spell highlight, cards that count only toward bigger spells get the muted `highlighted-later` class (`isLaterSource`), and partial sources (¼/½/¾) carry a `SourceShareBadge` whose tooltip lists every step of their worth ("¼ from mana value 4, ½ from 5"); full sources stay unmarked. The donut's inner (production) ring is **unweighted** — one pip per source card and color, sideboard included — so its selection (`colorProduction`, sharing the production axis with `spellSources`) highlights every source and shows no badges.
- Image handling is split into three services with strict separation of concerns:
  - **Import** (`DefaultCardsService`, `OracleCardsService`) — stores raw Scryfall URLs in DB, no disk access
  - **Download** (`ImageDownloadService`) — downloads images to disk, no DB writes. Target-aware: queries `default_cards__shadow` joined to `sets__shadow` when invoked with `--target=shadow`, so newly imported cards (still carrying `https://…` URLs) get cached locally during the shadow build. Querying live during a shadow run would return zero rows after the first successful sync and leave new cards pointing at the Scryfall CDN. A new version of an image lands **next to** the old one — live still points at the old file until the swap, and a failed download must not cost it — and `scryfall:update` deletes the superseded versions after the swap (`ImageOrphanScanner` → `ImageDownloadService::deleteSuperseded()`; set icons likewise via `SetsService::deleteSupersededIcons()`). Every download goes through `ScryfallService::storeAtomically()` (`.<name>.part` + rename; empty bodies refused), so no cut-short file can pass the "exists = cached" check. Only `https` URLs on a `*.scryfall.io` host are fetched (`ScryfallService::isScryfallDownload()`): the bulk catalog fails its step before anything is truncated when it names another host, and an image or SVG elsewhere counts as a failed download. Set and symbol SVGs go through `downloadSvg()`, which never throws: a failure is counted (`ScryfallRunStats::$svgDownloadsFailed`) and a set keeps its older icon. After the images step `scryfall:update` alerts (`warn`) when more downloads failed — card faces, art crops and SVGs together — than 50 and than 1% of the downloads it attempted (cached files are no attempts; `UpdateEverything::alertAboutFailedDownloads()`); fewer stay in the summary.
  - **Resolve** (`ResolveImagePathsService`) — updates DB URLs to local paths, no downloads. Prefers the version the URL names (any format) and falls back to an older version of the same card/face only when the new one is missing.
- **Image formats.** Scryfall serves WebP under the `image_uris` keys `display` (≙ `large`) and `art` (≙ `art_crop`), and drops `small`/`large`/`border_crop`/`art_crop` on 2027-01-01. `ScryfallImageService` prefers the WebP keys and owns the filename grammar (`{uuid}--{timestamp}(--{face}).{ext}`, ext from the URL; `stem()`, `uuidFromFilename()`, `isCardImageFace()` accept `webp`/`jpg`/`png`) — never match on `.jpg` again. A cached file with the same card, timestamp and face as the bulk's URL is current whatever its format (`ImageDownloadService::cachedVersion()`), so a format change alone never re-fetches. Prod and staging share the image folder, so staging's (manually refreshed) paths drift while prod replaces files; a staging `scryfall:update` re-resolves them.
- The final `scryfall:cache` step rebuilds the welcome-page stats cache (`welcome.scryfallStats`, stored with `Cache::forever`) so the next visitor doesn't pay the recursive `find` + `du` cost, and the banned & restricted lists behind the public `/b+r` page (`BannedRestrictedService::CACHE_KEY` — versioned, so bump it when the cached shape changes; an empty result is never cached). That page lists blanket bans the way Wizards' lists do — one line per category, not card by card: Conspiracies, ante cards and sticker/Attraction cards are recognised from the card data (`BannedRestrictedService::category()`), but the cards banned for offensive content have no marker in Scryfall's data and are a hand-kept name list (`OFFENSIVE_CARDS`). That page and the welcome page's Oracle card lookup (`OracleCardLookupService`, `GET /api/cards/lookup`) picture a card by its first regular paper printing (`FirstPrintingService` — the Alpha Sol Ring, not the newest printing decks default to); plain oldest-first would pick 2002-dated MTGO promos and serialized #0 cards. Can also be run standalone if the cache table is wiped.
- `scryfall:gc-images` cleans up downloaded image files no live card points at (`ImageOrphanScanner`). **Orphans:** files whose UUID is no longer in `default_cards` (Scryfall data corrections, foreign-language reshuffles, etc.), files outside the folder of their card's current set (images live under `{set code}/`, so a printing Scryfall moves to another set leaves its old copy behind), images the card no longer has (empty column — a lost back face), and `.part` leftovers. **Superseded versions:** a file *older* (by filename timestamp) than the one the card/face's column names, and only while that one is on disk — so a newer download that is not live yet (mid-sync, or a run aborted before its swap) and a card's last image are never deleted; a column still holding a Scryfall URL keeps every version. Defaults to dry-run; pass `--prune` to delete both — on production only, since staging shares the image folders but its dataset lags: anywhere else `--prune` is refused and nothing is deleted. `scryfall:update` runs the same scan after its swap: it deletes the superseded versions (plus superseded set icons and `.part` leftovers on the `set`/`symbol` disks) itself — the card images and symbols on production only, for the same reason; staging cleans only its own set icons — and only reports orphans, with a hint naming the `--prune` command. That step is housekeeping: a failure alerts (`warn`) and the run still refreshes the cache. Run `--prune` manually when the orphan count seems worth reclaiming.
- See `README.md` § "Artisan commands" for detailed documentation

**Shadow-table architecture (`scryfall:update`):**

The full update runs against `__shadow` build tables and atomically swaps them into live at the end. The site stays usable throughout — no maintenance mode, no downtime, no partial-state window.

- **Why:** the import strategy is truncate-then-insert. A mid-flight crash on the live tables leaves them empty/partial — every user-data FK (deck_cards.oracle_card_id, etc.) breaks until the next successful run. With shadow tables, the live tables are untouched until the swap's transaction puts a fully-built dataset in their place.
- **Tables in scope** (12): `sets`, `symbols`, `artists`, `bulk_data`, `oracle_cards`, `oracle_card_faces`, `legalities`, `default_cards`, `default_card_relations`, `rulings`, `oracle_card_translations`, `oracle_card_face_translations`. Single source of truth: `App\Services\Scryfall\Shadow\ShadowTableRegistry`.
- **Naming:** `<table>__shadow` during build, `<table>__retired` after the swap (dropped at end). Cleanup-on-startup drops both suffixes for any registered table — recovers from a crashed prior run automatically.
- **`CREATE TABLE … (LIKE … INCLUDING ALL)` copies columns, defaults, CHECK constraints and indexes, never FK constraints.** Shadow tables are intentionally built without FK constraints — the orphan validator (below) checks integrity via LEFT JOINs instead, and the swap re-adds the live tables' FK constraints. A Postgres FK references its parent table, not its name, so an FK pointing at `sets` (including user-data FKs from `deck_cards`/`card_stacks`/etc.) follows `sets` when it is renamed to `sets__retired` — and dropping the retired table would then fail. Hence the FKs are dropped before the renames and re-added after, naming the new tables.
- **Index names.** They are unique per schema, so a shadow's copied indexes get names derived from the shadow table (`sets__shadow_pkey`). The swap pairs each with the live index of the same shape and renames it to the live name after dropping the retired table, so migrations keep finding indexes by their Laravel names.
- **Orphan validation before swap.** `ShadowValidationService::findOrphans()` LEFT JOINs every internal scryfall FK plus every user-data FK into a swap table (`deck_cards.{oracle_card_id, default_card_id}`, `card_stacks`, `decks` and `containers` `.default_card_id` — `ShadowTableRegistryCoverageTest` keeps the list complete) against the shadow build. Non-zero abort is rare in practice (Scryfall almost never removes cards) — it'd mean a Scryfall card any user references has gone missing from the new dataset. On abort, the shadow tables stay on disk for inspection; cleanup-on-startup drops them next run. Recovery is manual case-by-case (oracle-id merge → UPDATE the user FK; printing reshuffle → re-resolve to a different valid printing; true removal → DELETE + email user).
- **Schema validation before swap.** `ShadowValidationService::findSchemaDrift()` aborts when a live swap table's columns or indexes (compared strictly by structure, via `Schema::getColumns()` / `getIndexes()`) no longer match its shadow — a deploy that migrated it mid-run; the swap would undo the migration. `ShadowSwapper` runs it inside the swap's transaction, right before the renames, so the window for a migration to slip in unseen is milliseconds; rerun the sync after an abort.
- **Row-count validation before swap.** `ShadowValidationService::findShrunkTables()` aborts when a shadow table is empty while live has rows, or a table of ≥1 000 live rows lost more than 10% — the orphan check cannot see tables no user data points into (an empty `rulings__shadow` passed it). `scryfall:update --allow-shrink` swaps anyway, for a deliberate change to what is imported.
- **The swap is one transaction** (`ShadowSwapper`). `captureForeignKeys()` reads every FK whose parent is a swap table from `pg_constraint` (internal FKs between swap tables AND user-data FKs into them; name + `pg_get_constraintdef()`), and `analyzeShadows()` collects planner statistics. Then, in one transaction with a 10 s `lock_timeout`: `dropForeignKeys()` → the schema check → `swap()` (each live table → `__retired`, each shadow → live, retired tables dropped, index names restored) → `addForeignKeys()`, which validates every row as it re-adds a constraint. Postgres DDL is transactional, so a failure anywhere — including a re-added constraint the new data violates, or a killed process — rolls everything back and live stays as it was; no FK can get lost in between. The orchestrator's alerting wrapper runs only after the rollback: Postgres refuses every statement in a failed transaction, and the alert writes its marker to the database cache. The swap locks every swap table and every table with an FK into one for its duration (well under a second of renames plus FK validation).
- **Failure handling:** any throw before swap (build failure, validation abort, etc.) leaves live tables byte-for-byte untouched. Every failed step alerts through `ScryfallFailureAlert` (a mail to `APP_CONTACT` via `ScryfallUpdateFailedNotification`); a mail that cannot be sent is logged, never rethrown, so it cannot mask the failure. A scheduled run that exits non-zero without having alerted (fatal error, killed process) is alerted by the schedule's `onFailure`; a cache marker (`ScryfallFailureAlert::SENT_MARKER`, cleared in `before()`) keeps an ordinary failure from alerting twice. A run due in maintenance mode is skipped with an alert (`evenInMaintenanceMode()` + `skip(skipWhileDownForMaintenance())` — without `evenInMaintenanceMode()` Laravel drops the event before any callback runs). Site keeps serving the previous-good dataset throughout.
- **Standalone sub-commands** default to `--target=live`. `scryfall:sets`, `scryfall:oracle` and `scryfall:default_cards` refuse it (see above). `scryfall:bulk` and `scryfall:symbols` truncate only once Scryfall's catalog has arrived (and, for bulk, validated); the streaming `rulings` and `translations` cannot, so a standalone one that fails mid-stream leaves its live tables empty — run those through `scryfall:update` outside debugging. `--target=shadow` is the orchestrator's invocation, which skips truncate (orchestrator did createLike) and writes to `<table>__shadow` instead.
- **The build commits without waiting for the disk.** From the first import step to `resolve-paths` the session runs with `synchronous_commit = off` (`ShadowTableService::waitForDiskOnCommit`): the build commits several hundred thousand single-row writes, and waiting ~1.5 ms for the WAL flush on each one cost about half of a run. A crash loses at most the last fraction of a second of commits, never corrupts them, and a crashed build is discarded anyway. The setting is reset before validation, so the swap's commit is durable.
- **Eloquent vs query builder:** every shadow-mode insert path uses `DB::table($shadowTable)->insert(...)` rather than `Model::create()` / `Model::insert()`, because Eloquent's hardcoded `$table` property can't be parameterized. Side effects: model `$casts` (e.g. `BulkData.updated_at = 'datetime'`) are NOT applied — `Carbon::parse()->toDateTimeString()` is needed before insert for any datetime-cast column. UUIDs that previously came from the `HasUuids` trait need explicit `Str::uuid()` (currently relevant in `ArtistsService`, `SymbolsService`, `RulingsService`).
- **Foundation services** in `app/Services/Scryfall/Shadow/`: `ShadowTableRegistry` (single source of truth — table list + FK restorations + FK check definitions), `ShadowTableService` (cleanup / createLike / analyze / capture, drop and add FKs / transaction / swap), `ShadowSwapper` (the transactional swap sequence), `ShadowValidationService` (FK orphan, row-count and schema checks). `ShadowTableService` is Postgres-only — its feature tests in `tests/Feature/Services/Shadow/` self-skip elsewhere; they run in the `Postgres` suite (`composer test:postgres`, in CI too) and on staging. `ShadowSwapper` (`tests/Unit/Services/Scryfall/Shadow/`) and the row-count check (`tests/Feature/ShadowValidationShrinkTest.php`) are covered on SQLite.

## Staging as Dev Environment

**The server itself is documented in the private repository `sscharfenberg/debbie`, checked out at `../debbie`** — network, disks, services, MixTape beside cantrip, secret locations, the live configuration (`snapshot/`, refreshed with `debbie-pull`) and the open work on the box (its issues). Read its `CLAUDE.md` and `infrastructure.md` before any work on debbie.

Staging (`https://cantrip.local`, LAN only) is used as a remote dev server — the same stack as production, on the same home server (`debbie`), avoiding a local Docker setup. It stays up, not in maintenance mode. Code reaches it as a tar upload of the working tree, with `vendor/`, `public/build` and the icon sprite built locally; exclude `public/hot`, `.env` and `storage/`. No Vite dev server runs on staging; **staging is always used with the workstation's dev server**: `npm run dev` running, the browser opted in once with `?dev-server=on` (`UseLocalDevServer`, `docs/development.md` § "Vite dev server for staging"), and staging's `.env` keeping `DEV_SERVER_URL=http://localhost:5173` active — without that line `?dev-server=on` does nothing and staging silently serves the last uploaded `public/build`. Before reviewing a frontend change there, check it: `curl -sk "https://cantrip.local/?dev-server=on" | grep -o localhost:5173 | wc -l` answers 2. `ct artisan …` (`resources/scripts/ct`) runs artisan there; `--prod` targets production. Layout, deploys, scheduler and backups: `docs/deployment.md`.

**The one exception is the end-to-end test database.** `docker-compose.e2e.yml` runs a throwaway Postgres 17 on port **5499** for the Playwright suite, because the deck-building core filters colour identity with regular expressions and SQLite cannot run them. It is not a development database and nothing in normal development touches it — dev still points at staging, as above. The port is 5499 rather than 5432, where another local project's development Postgres listens, and no port an ssh tunnel forwards. Before migrating, the harness also checks that the server answering is this container (`assertIsE2EDatabase`). See `docs/testing.md`.

===

<laravel-boost-guidelines>
=== foundation rules ===

# Laravel Boost Guidelines

The Laravel Boost guidelines are specifically curated by Laravel maintainers for this application. These guidelines should be followed closely to ensure the best experience when building Laravel applications.

## Foundational Context

This application is a Laravel application and its main Laravel ecosystems package & versions are below. You are an expert with them all. Ensure you abide by these specific packages & versions.

- php - 8.4+
- inertiajs/inertia-laravel (INERTIA_LARAVEL) - v3
- laravel/fortify (FORTIFY) - v1
- laravel/framework (LARAVEL) - v12
- laravel/prompts (PROMPTS) - v0
- laravel/boost (BOOST) - v2
- laravel/mcp (MCP) - v0
- laravel/pail (PAIL) - v1
- laravel/pint (PINT) - v1
- laravel/sail (SAIL) - v1
- phpunit/phpunit (PHPUNIT) - v11
- @inertiajs/vue3 (INERTIA_VUE) - v2
- vue (VUE) - v3
- eslint (ESLINT) - v9
- prettier (PRETTIER) - v3

## Skills Activation

This project has domain-specific skills available. You MUST activate the relevant skill whenever you work in that domain—don't wait until you're stuck.

- `inertia-vue-development` — Develops Inertia.js v3 Vue client-side applications. Activates when creating Vue pages, forms, or navigation; using <Link>, <Form>, useForm, or router; working with deferred props, prefetching, or polling; or when user mentions Vue with Inertia, Vue pages, Vue forms, or Vue navigation.

## Conventions

- You must follow all existing code conventions used in this application. When creating or editing a file, check sibling files for the correct structure, approach, and naming.
- Use descriptive names for variables and methods. For example, `isRegisteredForDiscounts`, not `discount()`.
- Check for existing components to reuse before writing a new one.

## Verification Scripts

- Do not create verification scripts or tinker when tests cover that functionality and prove they work. Unit and feature tests are more important.

## Application Structure & Architecture

- Stick to existing directory structure; don't create new base folders without approval.
- Do not change the application's dependencies without approval.

## Frontend Bundling

- If the user doesn't see a frontend change reflected in the UI, it could mean they need to run `npm run build`, `npm run dev`, or `composer run dev`. Ask them.

## Documentation Files

- You must only create documentation files if explicitly requested by the user.

## Replies

- Be concise in your explanations - focus on what's important rather than explaining obvious details.

=== boost rules ===

# Laravel Boost

- Laravel Boost is an MCP server that comes with powerful tools designed specifically for this application. Use them.

## Artisan Commands

- Run Artisan commands directly via the command line (e.g., `php artisan route:list`, `php artisan tinker --execute "..."`).
- Use `php artisan list` to discover available commands and `php artisan [command] --help` to check parameters.

## URLs

- Whenever you share a project URL with the user, you should use the `get-absolute-url` tool to ensure you're using the correct scheme, domain/IP, and port.

## Debugging

- Use the `database-query` tool when you only need to read from the database.
- Use the `database-schema` tool to inspect table structure before writing migrations or models.
- To execute PHP code for debugging, run `php artisan tinker --execute "your code here"` directly.
- To read configuration values, read the config files directly or run `php artisan config:show [key]`.
- To inspect routes, run `php artisan route:list` directly.
- To check environment variables, read the `.env` file directly.

## Reading Browser Logs With the `browser-logs` Tool

- You can read browser logs, errors, and exceptions using the `browser-logs` tool from Boost.
- Only recent browser logs will be useful - ignore old logs.

## Searching Documentation (Critically Important)

- Boost comes with a powerful `search-docs` tool you should use before trying other approaches when working with Laravel or Laravel ecosystem packages. This tool automatically passes a list of installed packages and their versions to the remote Boost API, so it returns only version-specific documentation for the user's circumstance. You should pass an array of packages to filter on if you know you need docs for particular packages.
- Search the documentation before making code changes to ensure we are taking the correct approach.
- Use multiple, broad, simple, topic-based queries at once. For example: `['rate limiting', 'routing rate limiting', 'routing']`. The most relevant results will be returned first.
- Do not add package names to queries; package information is already shared. For example, use `test resource table`, not `filament 4 test resource table`.

### Available Search Syntax

1. Simple Word Searches with auto-stemming - query=authentication - finds 'authenticate' and 'auth'.
2. Multiple Words (AND Logic) - query=rate limit - finds knowledge containing both "rate" AND "limit".
3. Quoted Phrases (Exact Position) - query="infinite scroll" - words must be adjacent and in that order.
4. Mixed Queries - query=middleware "rate limit" - "middleware" AND exact phrase "rate limit".
5. Multiple Queries - queries=["authentication", "middleware"] - ANY of these terms.

=== php rules ===

# PHP

- Always use curly braces for control structures, even for single-line bodies.

## Constructors

- Use PHP 8 constructor property promotion in `__construct()`.
    - `public function __construct(public GitHub $github) { }`
- Do not allow empty `__construct()` methods with zero parameters unless the constructor is private.

## Type Declarations

- Always use explicit return type declarations for methods and functions.
- Use appropriate PHP type hints for method parameters.

<!-- Explicit Return Types and Method Params -->
```php
protected function isAccessible(User $user, ?string $path = null): bool
{
    ...
}
```

## Enums

- Typically, keys in an Enum should be TitleCase. For example: `FavoritePerson`, `BestLake`, `Monthly`.

## Comments

- Prefer PHPDoc blocks over inline comments. Never use comments within the code itself unless the logic is exceptionally complex.

## PHPDoc Blocks

- Add useful array shape type definitions when appropriate.

=== inertia-laravel/core rules ===

# Inertia

- Inertia creates fully client-side rendered SPAs without modern SPA complexity, leveraging existing server-side patterns.
- Components live in `resources/js/Pages` (unless specified in `vite.config.js`). Use `Inertia::render()` for server-side routing instead of Blade views.
- ALWAYS use `search-docs` tool for version-specific Inertia documentation and updated code examples.
- IMPORTANT: Activate `inertia-vue-development` when working with Inertia Vue client-side patterns.

# Inertia v2

- Use all Inertia features from v1 and v2. Check the documentation before making changes to ensure the correct approach.
- New features: deferred props, infinite scrolling (merging props + `WhenVisible`), lazy loading on scroll, polling, prefetching.
- When using deferred props, add an empty state with a pulsing or animated skeleton.

=== laravel/core rules ===

# Do Things the Laravel Way

- Use `php artisan make:` commands to create new files (i.e. migrations, controllers, models, etc.). You can list available Artisan commands using `php artisan list` and check their parameters with `php artisan [command] --help`.
- If you're creating a generic PHP class, use `php artisan make:class`.
- Pass `--no-interaction` to all Artisan commands to ensure they work without user input. You should also pass the correct `--options` to ensure correct behavior.

## Database

- Always use proper Eloquent relationship methods with return type hints. Prefer relationship methods over raw queries or manual joins.
- Use Eloquent models and relationships before suggesting raw database queries.
- Avoid `DB::`; prefer `Model::query()`. Generate code that leverages Laravel's ORM capabilities rather than bypassing them.
- Generate code that prevents N+1 query problems by using eager loading.
- Use Laravel's query builder for very complex database operations.

### Model Creation

- When creating new models, create useful factories and seeders for them too. Ask the user if they need any other things, using `php artisan make:model --help` to check the available options.

### APIs & Eloquent Resources

- For APIs, default to using Eloquent API Resources and API versioning unless existing API routes do not, then you should follow existing application convention.

## Controllers & Validation

- Always create Form Request classes for validation rather than inline validation in controllers. Include both validation rules and custom error messages.
- Check sibling Form Requests to see if the application uses array or string based validation rules.

## Authentication & Authorization

- Use Laravel's built-in authentication and authorization features (gates, policies, Sanctum, etc.).

## URL Generation

- When generating links to other pages, prefer named routes and the `route()` function.

## Queues

- Use queued jobs for time-consuming operations with the `ShouldQueue` interface.

## Configuration

- Use environment variables only in configuration files - never use the `env()` function directly outside of config files. Always use `config('app.name')`, not `env('APP_NAME')`.

## Testing

- When creating models for tests, use the factories for the models. Check if the factory has custom states that can be used before manually setting up the model.
- Faker: Use methods such as `$this->faker->word()` or `fake()->randomDigit()`. Follow existing conventions whether to use `$this->faker` or `fake()`.
- When creating tests, make use of `php artisan make:test [options] {name}` to create a feature test, and pass `--unit` to create a unit test. Most tests should be feature tests.

## Vite Error

- If you receive an "Illuminate\Foundation\ViteException: Unable to locate file in Vite manifest" error, you can run `npm run build` or ask the user to run `npm run dev` or `composer run dev`.

=== laravel/v12 rules ===

# Laravel 12

- CRITICAL: ALWAYS use `search-docs` tool for version-specific Laravel documentation and updated code examples.
- Since Laravel 11, Laravel has a new streamlined file structure which this project uses.

## Laravel 12 Structure

- In Laravel 12, middleware are no longer registered in `app/Http/Kernel.php`.
- Middleware are configured declaratively in `bootstrap/app.php` using `Application::configure()->withMiddleware()`.
- `bootstrap/app.php` is the file to register middleware, exceptions, and routing files.
- `bootstrap/providers.php` contains application specific service providers.
- The `app/Console/Kernel.php` file no longer exists; use `bootstrap/app.php` or `routes/console.php` for console configuration.
- Console commands in `app/Console/Commands/` are automatically available and do not require manual registration.

## Database

- When modifying a column, the migration must include all of the attributes that were previously defined on the column. Otherwise, they will be dropped and lost.
- Laravel 12 allows limiting eagerly loaded records natively, without external packages: `$query->latest()->limit(10);`.

### Models

- Casts can and likely should be set in a `casts()` method on a model rather than the `$casts` property. Follow existing conventions from other models.

=== pint/core rules ===

# Laravel Pint Code Formatter

- If you have modified any PHP files, you must run `vendor/bin/pint --dirty --format agent` before finalizing changes to ensure your code matches the project's expected style.
- Do not run `vendor/bin/pint --test --format agent`, simply run `vendor/bin/pint --format agent` to fix any formatting issues.

=== phpunit/core rules ===

# PHPUnit

- This application uses PHPUnit for testing. All tests must be written as PHPUnit classes. Use `php artisan make:test --phpunit {name}` to create a new test.
- If you see a test using "Pest", convert it to PHPUnit.
- Every time a test has been updated, run that singular test.
- When the tests relating to your feature are passing, ask the user if they would like to also run the entire test suite to make sure everything is still passing.
- Tests should cover all happy paths, failure paths, and edge cases.
- You must not remove any tests or test files from the tests directory without approval. These are not temporary or helper files; these are core to the application.

## Running Tests

- Run the minimal number of tests, using an appropriate filter, before finalizing.
- To run all tests: `php artisan test --compact`.
- To run all tests in a file: `php artisan test --compact tests/Feature/ExampleTest.php`.
- To filter on a particular test name: `php artisan test --compact --filter=testName` (recommended after making a change to a related file).

=== inertia-vue/core rules ===

# Inertia + Vue

Vue components must have a single root element.
- IMPORTANT: Activate `inertia-vue-development` when working with Inertia Vue client-side patterns.

</laravel-boost-guidelines>
