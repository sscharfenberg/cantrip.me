# FormatProfile

Construction rules for Magic: The Gathering formats, expressed as PHP classes.

## Two orthogonal layers

Deckbuilding in a given format is governed by two separate questions:

1. **Is this card in the pool?** — legality / banned list.
2. **Can this card slot into my deck?** — deck size, copy limits, singleton,
   commander, color identity, companion placement.

These layers are independent: Brawl and Commander share the same construction
rules (100-card singleton, color identity, one commander) but draw from
completely different pools. Standard and Modern share the same construction
rules (60/15/4) but draw from different pools.

Mixing the two layers is how format code turns into a tangled mess. We keep
them strictly separated.

### Layer 1 — Pool (data)

Card legality is **data**, not code. The `legalities` pivot table is populated
from Scryfall's bulk data and holds one row per `(oracle_card, format)` pair
with a `CardLegality` status (`legal`, `banned`, `restricted`, `not_legal`).

Use `OracleCard::legalIn($format)` to filter by pool. There is no
`PauperProfile`, no `ModernProfile`, no `BrawlProfile` — these formats differ
only in their pool, and the pivot already answers that.

```php
$query = OracleCard::query()->legalIn(CardFormat::Pauper)->limit(20);
FoldedSearch::whereContains($query, 'name', $term); // typed text, matched literally: ignores case and accents
$cards = $query->get();
```

The `FormatProfile::isInPool()` method is an **overlay hook** for pool rules
that a pivot cannot express — Canadian Highlander points, house bans, custom
cube lists. Default implementation returns `true` and trusts the pivot.

The command zone can have a pool of its own. Pauper Commander's commander is
an uncommon creature, Vehicle or Spacecraft (legendary or not), and a
Background beside it must be uncommon too; Scryfall's `paupercommander`
legality describes the rest of the deck only, where those cards are
`not_legal`. A profile names the rarity with `FormatProfile::commanderRarity()`
(null everywhere else), and `CommandZoneService::inCommandZonePool()` then
judges a command-zone card by the format's bans and its printings — at that
rarity, on paper or Magic Online, outside joke and memorabilia sets
(`DefaultCard::scopeTraditionalPrintingAt()`). The picker, the server-side
validation of a pick, the deck list import and the legality panel all ask it.

### Layer 2 — Construction rules (code)

Everything else — min/max deck size, max copies, singleton, commander
requirements, color identity, signature spells, companion placement — lives
in a `FormatProfile` subclass.

## Why six classes instead of twenty-one

`CardFormat` has 21 cases, but most of them share rules with another format
and only differ by pool. After collapsing duplicates we are left with:

| Profile               | Formats covered                                                                 |
| --------------------- | ------------------------------------------------------------------------------- |
| `ConstructedProfile`  | Standard, Pioneer, Modern, Legacy, Vintage, Pauper, Penny, Premodern, Oldschool, Alchemy, Historic, Timeless, Future |
| `CommanderProfile`    | Commander, Duel, Brawl, PauperCommander, Predh                                  |
| `StandardBrawlProfile` | StandardBrawl (extends Commander with 60-card deck)                            |
| `OathbreakerProfile`  | Oathbreaker (extends Commander, 60 cards, a signature spell per Oathbreaker)    |
| `GladiatorProfile`    | Gladiator (100 singleton, no commander)                                         |

The mapping lives in `CardFormat::rules()` as a `match` expression. Adding a
new Scryfall format is usually a one-line addition to that match — or zero
lines if it's just another constructed pool (the `default` arm catches it).

## Partner Oathbreakers

An Oathbreaker with a partner ability ("Partner with Rowan Kenrith", plain
Partner) may share the command zone with a second planeswalker it pairs
with, so `OathbreakerProfile::maxCommanders()` is 2. Each Oathbreaker has its
own signature spell, inside its own colour identity: four command-zone cards,
all of them among the 60. Their rows carry the roles `commander` +
`signature_spell` and `partner` + `partner_signature_spell`;
`DeckCardRole::oathbreakerRole()` names the Oathbreaker a spell belongs to.
The deck's colour identity is both Oathbreakers' — never a spell's.

A partner Oathbreaker is a planeswalker that pairs by the partner keywords
(`CommandZoneService::pairsWithCommander()`; a partner creature pairs by
keyword too, but is no Oathbreaker). `CommandZonePick` holds each picked
spell to its own Oathbreaker's colours and refuses a partner's spell without
a partner; `DeckValidator` judges the spells already in a deck the same way.

## canAddCopy is stateless

`FormatProfile::canAddCopy()` deliberately does not query the database. The
caller passes in the current copy count:

```php
$profile = $deck->format->rules();
$result = $profile->canAddCopy(
    card: $card,
    currentCopies: $existingCopies,
);

if (! $result->allowed) {
    return back()->withErrors(['card' => $result->reason->value]);
}
```

This keeps the profile pure, easy to unit test, and lets the caller batch DB
lookups once per request instead of once per card. Returns an immutable
`AddCopyResult` value object — `allowed()` or `denied($reason)` where
`$reason` is an `AddCopyFailure` enum case.

The deck size is not checked at all. Building past `maxDeckSize()` and cutting
down afterwards is a common way to build, so adding is never refused for it —
`DeckValidator` reports the oversized deck as a `deck_size_max` violation
instead.

Color identity is not checked inside `canAddCopy()` either — it needs the
command zone. The deck card search filters by `Deck::colorIdentity()` (the
commander and partner rows' identities), and `DeckValidator` reports a card
outside it.

## Frontend consumption

The Vue frontend never switches on format names. Instead, the backend ships
the profile via `toArray()` as a capability bag:

```json
{
  "format": "commander",
  "minDeckSize": 100,
  "maxDeckSize": 100,
  "maxSideboardSize": 0,
  "maxCopies": 1,
  "isSingleton": true,
  "requiresCommander": true,
  "maxCommanders": 2,
  "enforcesColorIdentity": true,
  "hasSignatureSpell": false,
  "companionPlacement": "outside"
}
```

Vue templates switch on the flags:

```vue
<CommanderPicker v-if="profile.requiresCommander" />
<SignatureSpellPicker v-if="profile.hasSignatureSpell" />
<CompanionSlot v-if="profile.companionPlacement === 'outside'" />
```

Adding a new rule is a three-step change: add the method to `FormatProfile`,
override it in the subclass that differs, add it to `toArray()`. The
frontend sees it on the next Inertia response without any TypeScript churn
beyond widening the capability type.

## Files

```
app/Formats/
├── Capabilities/
│   ├── AddCopyFailure.php      # enum of denial reasons
│   ├── AddCopyResult.php       # readonly value object
│   └── CompanionPlacement.php  # enum: Sideboard | Outside
├── FormatProfile.php           # abstract base with constructed defaults
├── ConstructedProfile.php      # marker subclass (no overrides)
├── CommanderProfile.php        # 100 singleton + commander + CI
├── StandardBrawlProfile.php    # 60-card Commander variant
├── OathbreakerProfile.php      # 60-card + a signature spell per Oathbreaker
├── GladiatorProfile.php        # 100 singleton, no commander
└── README.md
```