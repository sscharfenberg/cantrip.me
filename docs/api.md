# Public API

Another site's server reads cantrip.me as JSON: public decks, to show, playtest or import them. Every request sends an
API token, which a cantrip.me account makes on its dashboard; the API is for servers, not for scripts in a page. The
same documentation, for visitors, is the public page `/help/api` (`resources/app/pages/Guest/Help/ApiHelp.vue`).
Change it, this file and the code together:

| Part | File |
|------|------|
| Routes | `routes/api.php`, `prefix('v1')` |
| Tokens | `app/Services/PublicApi/ApiTokens.php`, `app/Http/Middleware/AuthenticateApiToken.php` |
| Limits, suspension | `app/Http/Middleware/ThrottlePublicApi.php`, `app/Services/PublicApi/ApiViolations.php`, `php artisan api:unsuspend` |
| Dashboard | `app/Http/Controllers/User/ApiTokenController.php` |
| Headers, ETag | `app/Http/Middleware/PublicApiResponse.php` |
| JSON errors | `bootstrap/app.php`, `shouldRenderJsonWhen` |
| Decks | `app/Http/Controllers/Api/PublicDeckController.php`, `app/Http/Resources/PublicApi/PublicDeckResource.php` |
| Tests | `tests/Feature/PublicApi/`, `tests/Feature/PublicDeckApiTest.php` |

## Tokens

A signed-in user makes a token in the dashboard's "API tokens" section: a name to tell it apart (which server holds
it), then the password, unless confirmed in the last hours. The token is shown once, in full; the dashboard lists it
afterwards by name, its last four characters, when it was made and when it was last used, and deletes it. An account
holds at most 5 tokens, and its address gets a mail for every new one.

A token reads what anyone may see — public decks — and nothing private, its own account's included.

```bash
curl -H "Authorization: Bearer cantrip_…" https://cantrip.me/api/v1/decks/0193a5c4-7e2b-7d41-9f0a-3c5e8b2d1a6f
```

- **Format:** `cantrip_` and 40 letters and digits. Only its SHA-256 is stored (`api_tokens.token_hash`), with its
  last four characters (`hint`) to tell it apart; a lost token is deleted and replaced, never shown again.
- **Header only:** `Authorization: Bearer <token>`. A token anywhere else (a query string) is not read.
- **Server to server:** no CORS header is sent (`config/cors.php` covers no path), so a page on another site cannot
  read an answer. A token in a page's script would be every visitor's.
- Without a valid token a request answers **401** with `WWW-Authenticate: Bearer realm="cantrip.me"`. An address
  sending more than 10 refused requests a minute — without a valid token, or with a suspended account's — answers
  **429** to them for the rest of the minute; a working token from the same address is never held up, since the
  address may be shared.

## Limits

Per account, all of its tokens together — a second token buys no more:

- **60 requests a minute** and **120 a day**, the day a calendar day in UTC.
- Every request a valid token makes counts, whatever it answers: a 304 and a 404 too.
- Every answer carries `X-RateLimit-Limit` (the day's limit), `X-RateLimit-Remaining` (what is left of it) and
  `X-RateLimit-Reset` (the Unix time of the next UTC midnight). A request past either limit answers **429** with
  `Retry-After` in seconds.
- **Suspension:** refused requests are recorded per account and day (`api_violations`: the day and in how many minutes
  requests were refused — at most one write a minute, so a client that keeps sending costs no writes — no address,
  deleted after 90 days). An account refused on 3 different days within 7 has its API access
  suspended: every request answers **403**, its address gets a mail, and the dashboard says so. Only
  `php artisan api:unsuspend <email>` lifts it (without an address it lists the suspended accounts), and forgets the
  days that led to it. The account is suspended, not the token, so a new token is no way around it.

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

## Status codes

| Status | Meaning |
|--------|---------|
| 200 | The answer. |
| 304 | Unchanged since the ETag sent in `If-None-Match`; no body. |
| 401 | No token, or one that is malformed, unknown or deleted. |
| 403 | The account's API access is suspended. |
| 404 | Nothing public with this id, or an unknown path under `/api/v1`. |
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

## Stability

Version 1 keeps its fields: fields may be added, none is renamed, retyped or removed. A change that would break a
caller is a new version beside this one (`/api/v2`), with its own resource class.
