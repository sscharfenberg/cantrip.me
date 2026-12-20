# Public API

Another site's server reads cantrip.me as JSON: public decks and containers, to show, playtest or import them, and
statistics — its own account's and the whole site's. Every request sends an API token, which a cantrip.me account
makes on its dashboard; the API is for servers, not for scripts in a page. The same documentation, for visitors, is on
public pages: `/help/api`, the overview (mission, tokens, limits, blocked accounts, status codes, caching, terms of
use), and a page for each endpoint, `/help/api/decks`, `/help/api/containers` and `/help/api/stats`
(`resources/app/pages/Guest/Help/Api*Help.vue`, their numbers from the code through `HelpController`). Change them,
this file and the code together.

The API is there so that nobody is trapped on cantrip.me: another site imports decks, containers and statistics by
their address instead of a file exported here and imported there. It stays open to every site that does not abuse
that trust.

| Part | File |
|------|------|
| Routes | `routes/api.php`, `prefix('v1')` |
| Tokens | `app/Services/PublicApi/ApiTokens.php`, `app/Http/Middleware/AuthenticateApiToken.php` |
| Limits, blocked accounts | `app/Http/Middleware/ThrottlePublicApi.php`, `app/Services/PublicApi/ApiViolations.php`, `php artisan api:unsuspend` |
| Dashboard | `app/Http/Controllers/User/ApiTokenController.php` |
| Headers, ETag | `app/Http/Middleware/PublicApiResponse.php` |
| JSON errors | `bootstrap/app.php`, `shouldRenderJsonWhen` |
| Decks | `app/Http/Controllers/Api/PublicDeckController.php`, `app/Http/Resources/PublicApi/PublicDeckResource.php` |
| Containers | `app/Http/Controllers/Api/PublicContainerController.php`, `app/Http/Resources/PublicApi/PublicContainerResource.php` |
| Statistics | `app/Http/Controllers/Api/PublicStatsController.php`, `app/Services/PublicApi/PublicStats.php`, `app/Services/StatsService.php` |
| Help pages | `resources/app/pages/Guest/Help/Api*Help.vue`, `ApiFieldTable.vue`, `ApiHelpNav.vue`, `app/Http/Controllers/HelpController.php` |
| Tests | `tests/Feature/PublicApi/`, `tests/Feature/PublicDeckApiTest.php`, `resources/app/pages/Guest/Help/__tests__/` |

## Tokens

A signed-in user makes a token in the dashboard's "API tokens" section: a name to tell it apart (which server holds
it), then the password, unless confirmed in the last hours. The token is shown once, in full; the dashboard lists it
afterwards by name, its last four characters, when it was made and when it was last used, and deletes it. An account
holds at most 5 tokens, and its address gets a mail for every new one.

A token reads what anyone may see — public decks and containers, the site's statistics — and its own account's
statistics; nothing else private, its own account's decks and containers included.

```bash
curl -H "Authorization: Bearer cantrip_…" https://cantrip.me/api/v1/decks/0193a5c4-7e2b-7d41-9f0a-3c5e8b2d1a6f
```

- **Format:** `cantrip_` and 40 letters and digits. Only its SHA-256 is stored (`api_tokens.token_hash`), with its
  last four characters (`hint`) to tell it apart; a lost token is deleted and replaced, never shown again.
- **Header only:** `Authorization: Bearer <token>`. A token anywhere else (a query string) is not read.
- **Server to server:** no CORS header is sent (`config/cors.php` covers no path), so a page on another site cannot
  read an answer. A token in a page's script would be every visitor's.
- Without a valid token a request answers **401** with `WWW-Authenticate: Bearer realm="cantrip.me"`. An address
  sending more than 10 refused requests a minute — without a valid token, or with a blocked account's — answers
  **429** to them for the rest of the minute; a working token from the same address is never held up, since the
  address may be shared.

## Limits

Per account, all of its tokens together — a second token buys no more:

- **60 requests a minute** and **120 a day**, the day a calendar day in UTC.
- Every request a valid token makes counts, whatever it answers: a 304 and a 404 too.
- Every answer carries `X-RateLimit-Limit` (the day's limit), `X-RateLimit-Remaining` (what is left of it) and
  `X-RateLimit-Reset` (the Unix time of the next UTC midnight). A request past either limit answers **429** with
  `Retry-After` in seconds.
- **Blocked accounts:** refused requests are recorded per account and day (`api_violations`: the day and in how many
  minutes requests were refused — at most one write a minute, so a client that keeps sending costs no writes — no
  address, deleted after 90 days). An account refused on 3 different days within 7 is blocked from the API
  (`users.api_suspended_at`): every request with any of its tokens answers **403**, no new token can be made, its
  address gets a mail, and the dashboard says so. The block never ends by itself: only
  `php artisan api:unsuspend <email>` lifts it (without an address it lists the blocked accounts), and forgets the days
  that led to it. The account is blocked, not the token, so a new token is no way around it.

## Decks

### Request

```
GET /api/v1/decks/{id}
```

`{id}` is the deck's id, the last part of its page's address: `https://cantrip.me/decks/{id}`. `HEAD` works too. The
deck id in the examples is made up, so the request below answers 404; the card ids in the example answer are real
Scryfall ids.

```bash
curl -H "Authorization: Bearer cantrip_…" https://cantrip.me/api/v1/decks/0193a5c4-7e2b-7d41-9f0a-3c5e8b2d1a6f
```

### Who sees what

- **Public decks only, the same for every token.** The routes in `routes/api.php` see no session, and the controller
  looks the deck up itself rather than through the `{deck}` route binding, which lets an owner see their private
  decks. A private deck, a deleted one, an unknown id and a malformed one all answer 404 — the owner's own token
  included. A deck made private answers 404 from that moment.
- **By id only.** No endpoint lists or searches public decks: a deck is shared by handing out its address, as on the
  site.
- **Read only.** `GET` and `HEAD`; any other method answers 405.
- **Nothing about the owner or their collection:** no user name or id, no claims, coverage, availability, deckbox or
  containers, no prices or worth. A card's `finish` and `proxy` are the deck's plan for it (`deck_cards.finish`,
  `deck_cards.proxy`), never those of a copy the owner holds. The deck's state (planned, built, archived) is left out too.
- **No image addresses.** Images on cantrip.me are copies of Scryfall's, served from a home server; a caller gets them
  from Scryfall through `scryfall_card_id` (`https://api.scryfall.com/cards/{scryfall_card_id}`), following Scryfall's API
  guidelines.
- **No legality.** The deck page's rule check is not part of the answer.
- **No owner switch.** Public means readable by anyone, on the page, as CSV or through the API.

### Answer

One object under `data`. Cards in each list are sorted by name, then by `scryfall_card_id`, so the same deck always gives
the same bytes (and the same ETag).

```json
{
    "data": {
        "id": "0193a5c4-7e2b-7d41-9f0a-3c5e8b2d1a6f",
        "name": "Atraxa Counters",
        "format": "commander",
        "description": "Proliferate everything.",
        "colors": ["W", "U", "B", "G"],
        "bracket": 3,
        "url": "https://cantrip.me/decks/0193a5c4-7e2b-7d41-9f0a-3c5e8b2d1a6f",
        "updated_at": "2026-12-15T10:42:07Z",
        "command_zone": {
            "commander": {
                "name": "Atraxa, Praetors' Voice",
                "quantity": 1,
                "scryfall_oracle_id": "7e6b9b59-cd68-4e3c-827b-38833c92d6eb",
                "scryfall_card_id": "b2e330dd-7cd3-445d-9c05-56e4a57526e9",
                "set": "cm2",
                "collector_number": "10",
                "finish": "foil",
                "proxy": false,
                "category": null
            },
            "partner": null,
            "signature_spell": null,
            "partner_signature_spell": null,
            "companion": null
        },
        "main": [
            {
                "name": "Sol Ring",
                "quantity": 1,
                "scryfall_oracle_id": "6ad8011d-3471-4369-9d68-b264cc027487",
                "scryfall_card_id": "46ca0b66-a000-4483-b916-f5b89e710244",
                "set": "cmm",
                "collector_number": "410",
                "finish": "nonfoil",
                "proxy": false,
                "category": "Ramp"
            }
        ],
        "sideboard": [],
        "maybeboard": []
    }
}
```

### Deck fields

| Field | Type | Meaning |
|-------|------|---------|
| `id` | string (UUID) | The deck's id. |
| `name` | string | The deck's name. |
| `format` | string | The format as Scryfall's legalities name it (`App\Enums\CardFormat`): `commander`, `oathbreaker`, `paupercommander`, `modern`, … |
| `description` | string \| null | The deck's description. |
| `colors` | string[] | The deck's colours from its command zone (`decks.colors`), WUBRG order; empty outside the commander formats. |
| `bracket` | integer \| null | The Commander bracket, 1 to 5. |
| `url` | string | The deck's page. |
| `updated_at` | string (ISO 8601, UTC) | The deck's or one of its cards' last change, as the deck page shows it. Removing a card moves no timestamp: compare ETags to notice every change. |
| `command_zone` | object | `commander`, `partner`, `signature_spell`, `partner_signature_spell`, `companion`: each a card or `null`. |
| `main` | card[] | The main deck, without the command zone. |
| `sideboard` | card[] | The sideboard. |
| `maybeboard` | card[] | The maybeboard: cards considered, not part of the deck. |

### Card fields

Every card, in the command zone as in the lists, has the same fields.

| Field | Type | Meaning |
|-------|------|---------|
| `name` | string | The card's name; a double-faced card's faces joined with ` // `. |
| `quantity` | integer | How many copies. |
| `scryfall_oracle_id` | string (UUID) | Scryfall's `oracle_id`: the card, whatever its printing (`oracle_cards.id`). |
| `scryfall_card_id` | string (UUID) | Scryfall's `id` of the printing chosen for the deck (`default_cards.id`). |
| `set` | string | The printing's set code, lower case. |
| `collector_number` | string | The printing's collector number. |
| `finish` | string | `nonfoil`, `foil` or `etched`: the deck's plan. |
| `proxy` | boolean | `true` when the deck plans the card as a proxy. |
| `category` | string \| null | The deck's own group the card is in. |

## Containers

### Request

```http
GET /api/v1/containers/{id}?page=1&per_page=100
```

`{id}` is the container's id, the last part of its page's address on cantrip.me
(`https://cantrip.me/containers/{id}`). The cards come a page at a time: `page` from 1 (default 1), `per_page` card
stacks from 1 to 500 (default 100). Anything else answers 422 with its reason. A page past the last answers 200 with
no cards.

```bash
curl -H "Authorization: Bearer cantrip_…" "https://cantrip.me/api/v1/containers/0193a5c4-7e2b-7d41-9f0a-3c5e8b2d1a6f?per_page=500"
```

### Who sees what

- **Public containers only, the same for every token.** `PublicContainerController` looks the container up itself
  rather than through the `{container}` route binding, so a private container, a deleted one, an unknown id and a
  malformed one all answer 404 — the owner's own token included.
- **Nothing about the owner, their decks or prices:** no user name or id, no claims (they would name the decks, private
  ones too, that hold a card), no deckbox, no prices or worth.

### Answer

The container under `data`, the page under `meta`. Cards are card stacks — copies of one printing with the same
finish, language, condition and proxy flag — ordered by name, set, collector number and id, so a page holds the same
cards while the container does.

```json
{
    "data": {
        "id": "0193a5c4-7e2b-7d41-9f0a-3c5e8b2d1a6f",
        "name": "Trade binder",
        "type": "binder",
        "custom_type": null,
        "description": "Everything here is for trade.",
        "url": "https://cantrip.me/containers/0193a5c4-7e2b-7d41-9f0a-3c5e8b2d1a6f",
        "updated_at": "2026-12-20T10:15:00Z",
        "card_count": 32,
        "cards": [
            {
                "name": "Sol Ring",
                "quantity": 2,
                "scryfall_oracle_id": "6ad8011d-3471-4369-9d68-b264cc027487",
                "scryfall_card_id": "8d3c1b8c-1a3e-4bd8-9aef-1d6d0f6b2b1c",
                "set": "cmd",
                "collector_number": "263",
                "finish": "foil",
                "language": "de",
                "condition": "light_played",
                "proxy": false
            }
        ]
    },
    "meta": {
        "page": 1,
        "per_page": 100,
        "total": 1,
        "last_page": 1
    }
}
```

### Container fields

| Field | Type | Meaning |
|-------|------|---------|
| `id` | string | The container's id. |
| `name` | string | The container's name. |
| `type` | string | `binder`, `deckbox`, `display`, `box`, `cube`, `tin`, `Toploader` or `other`. |
| `custom_type` | string \| null | The owner's own word for an `other` container. |
| `description` | string \| null | The container's description. |
| `url` | string | The container's page on cantrip.me. |
| `updated_at` | string | When the container or one of the cards in it last changed, ISO 8601 in UTC. A card taken out moves no timestamp: compare ETags to notice every change (`card_count` and `total` change with it). |
| `card_count` | integer | Copies in the container, on every page together. |
| `cards` | array | This page's cards. |

### Container card fields

| Field | Type | Meaning |
|-------|------|---------|
| `name` | string | The printing's name; a double-faced card's faces joined with ` // `. |
| `quantity` | integer | How many copies. |
| `scryfall_oracle_id` | string | Scryfall's `oracle_id`: the card, whatever its printing. |
| `scryfall_card_id` | string | Scryfall's `id` of the printing. |
| `set` | string | The printing's set code, lower case. |
| `collector_number` | string | The printing's collector number. |
| `finish` | string | `nonfoil`, `foil` or `etched`. |
| `language` | string | The copies' language: `en`, `de`, `fr`, `it`, `es`, `pt`, `ja`, `ko`, `zhs`, `zht`, `ru` or `ph`. |
| `condition` | string \| null | `mint`, `near_mint`, `excellent`, `good`, `light_played`, `played` or `poor`; null where the owner named none. |
| `proxy` | boolean | Whether the copies are proxies. |

### Page fields

| Field | Type | Meaning |
|-------|------|---------|
| `page` | integer | This page. |
| `per_page` | integer | Card stacks a page holds. |
| `total` | integer | Card stacks in the container. |
| `last_page` | integer | The last page that holds cards (1 for an empty container). |

## Statistics

### Request

```http
GET /api/v1/stats/account
GET /api/v1/stats/site
```

- **`account`:** the token's own account — its decks, private ones included, and its collection, as its decks and
  collection pages count them. The one answer about a single account, and only ever the token's own.
- **`site`:** every deck and collection on cantrip.me together, as the welcome page counts them. Kept 5 minutes per
  currency, so it changes at most that often.

Worth is in the token owner's currency (`currency`), as cantrip.me shows it to them: a proxy is worth nothing, a card
without a price neither. `account` prices a deck's claimed copies by the collection's cards, as the decks page does;
`site` prices every deck by its plan, nobody's claims counted, so it is the same for everyone of a currency. No count
is folded into an "other" slice, as the pages' charts fold them.

### Statistics fields

| Field | Type | Meaning |
|-------|------|---------|
| `currency` | string | `eur` or `usd`: the currency of every worth and price. |
| `decks` | object | The decks, below. |
| `collection` | object | The collection, below. |

### Deck statistics

| Field | Type | Meaning |
|-------|------|---------|
| `total` | integer | Decks, archived ones included. |
| `worth` | object | `total`, `average` and `median` of the decks' worth. |
| `formats` | object | Decks per format, most first. |
| `states` | object | Decks per state: `planned`, `built`, `archived`. |
| `colors` | object | Decks with each colour (`W`, `U`, `B`, `R`, `G`) in their colour identity. |
| `card_types` | object | `account` only: copies of each card type in the decks' main decks, command zones and companions, a card of two types counting in both. |

### Collection statistics

| Field | Type | Meaning |
|-------|------|---------|
| `cards` | integer | Copies. |
| `unique_cards` | integer | Printings. |
| `containers` | integer | Containers. |
| `worth` | number | What the copies are worth. |
| `container_types` | object | Containers per type, most first. |
| `rarities` | object | Copies per rarity: `common`, `uncommon`, `rare`, `mythic`. |
| `top_sets` | array | The five sets with the most copies: `code`, `name` and `cards`. |
| `most_valuable_card` | object \| null | The card with the highest price of one copy: `name`, `price` and `printings_owned`. |
| `most_owned_card` | object \| null | The card with the most copies, basic lands left out: `name`, `copies` and `printings_owned`. |

## Status codes

| Status | Meaning |
|--------|---------|
| 200 | The answer. |
| 304 | Unchanged since the ETag sent in `If-None-Match`; no body. |
| 401 | No token, or one that is malformed, unknown or deleted. |
| 403 | The account is blocked from the API. |
| 404 | Nothing public with this id, or an unknown path under `/api/v1`. |
| 422 | A query value out of range (`page`, `per_page`); `message` names it. |
| 405 | A method other than `GET` or `HEAD`. |
| 429 | Past a limit; `Retry-After` says when to ask again. |

Every answer is JSON, whatever the request's `Accept` header (`shouldRenderJsonWhen` in `bootstrap/app.php` for the
errors no route's middleware sees). An error carries its reason under `message` and nothing else, the same on every
server — a server running with `APP_DEBUG` (staging) adds no trace:

```json
{
    "message": "No public deck with this id."
}
```

A private deck, a deleted one and an id that never existed give the same reason.

## Headers and caching

- **ETag:** a SHA-256 of the body, so it changes with every change of the answer, a removed card included. Sent back
  in `If-None-Match`, an unchanged answer is a 304 without a body — it still counts against the limits. Compared
  weakly: nginx turns the tag into `W/"…"` when it compresses the answer.
- **`Cache-Control: private, no-cache`** and **`Vary: Authorization`** on a 200: only the caller may keep an answer,
  and must revalidate it before use, so a deck made private is never served from a cache. Errors are `no-store`.
- **No CORS:** no `Access-Control-Allow-Origin`, not on a preflight either.
- **No cookies:** the API's routes have no session, and the staging dev-server switch (`UseLocalDevServer`) leaves
  them alone.
- **`X-Robots-Tag: noindex`:** search engines keep to the pages.
- **CSP:** the global policy is sent as on every response; a JSON answer is not affected by it.
- **WAF:** a `GET` without a body carries no free text and needs no exclusion; the `Authorization` header is no
  request field.

## Terms of use

The overview page states them; whoever makes a token agrees to them for every server that holds it:

- Any site, commercial or not, may import a deck or container when one of its users asks for it — what the API is for.
  The imported copy belongs to that user; the credit and 404 rules below do not apply to it.
- No selling access to the API or to what it answers, no paid feature built on it: an import costs the site's users
  nothing.
- A deck or container is fetched because someone asked for it, never harvested in bulk (no crawling public decks into
  a database of one's own).
- Where a deck or container is shown as cantrip.me's, not as an imported copy: cantrip.me named as the source, with a
  link to its page (`url`); when it answers 404 it was made private or deleted, and what was kept of it is removed.
- An account's statistics are shown only as its owner wants.
- Cards come as Scryfall ids; images and other card data come from Scryfall under its guidelines. The API passes on
  no data from other sites — no EDHREC rank, whose terms allow personal use only.
- Within the limits: answers kept a while and checked by ETag, never spread over several accounts.

An account that breaks them may be blocked from the API (`users.api_suspended_at`, set by hand), lifted like any
other block by `php artisan api:unsuspend`.

## Stability

Version 1 keeps its fields: fields may be added, none is renamed, retyped or removed. A change that would break a
caller is a new version beside this one (`/api/v2`), with its own resource class.
