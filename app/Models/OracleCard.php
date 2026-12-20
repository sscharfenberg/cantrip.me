<?php

namespace App\Models;

use App\Enums\CardFormat;
use App\Enums\CardLegality;
use App\Enums\Scryfall\ScryfallCardLayout;
use App\Enums\Scryfall\ScryfallLang;
use App\Enums\Scryfall\ScryfallRarity;
use App\Services\Scryfall\GameChangerListCheck;
use App\Services\Scryfall\RulingsService;
use App\Services\Scryfall\TranslationsService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class OracleCard extends Model
{
    use HasUuids;

    /**
     * The data type of the primary key ID.
     *
     * @var string
     */
    protected $keyType = 'string';

    /**
     * Indicates if the model's ID is auto-incrementing.
     *
     * @var bool
     */
    public $incrementing = false;

    /**
     * The table associated with the model.
     *
     * @var string
     */
    protected $table = 'oracle_cards';

    /**
     * The primary key associated with the table.
     *
     * @var string
     */
    protected $primaryKey = 'id';

    /**
     * Disable use of timestamps. Since we do a full DB insert, we do not need timestamps
     *
     * @var bool
     */
    public $timestamps = false;

    /**
     * The attributes that are mass assignable.
     *
     * @var array
     */
    protected $fillable = [
        'id',
        'name',
        'searchable_name',
        'collector_number',
        'layout',
        'lang',
        'cmc',
        'color_identity',
        'type_line',
        'produced_mana',
        'reserved',
        'game_changer',
        'mld',
        'fetch_pattern',
        'land_search_pattern',
        'scryfall_uri',
        'edhrec_rank',
        'edhrec_uri',
    ];

    /**
     * The Game Changers Wizards files under "Permanent Fast Mana"
     * (Commander Brackets, December 14, 2026): none in bracket 3, at most
     * three in bracket 4. Scryfall marks Game Changers (`game_changer`) but
     * not their category, so this is a hand-kept list; `scryfall:update`
     * warns when a card on it stops being a Game Changer and when a new
     * Game Changer appears ({@see GameChangerListCheck}).
     */
    public const PERMANENT_FAST_MANA = [
        'Ancient Tomb',
        'Chrome Mox',
        "Gaea's Cradle",
        'Gemstone Caverns',
        'Grim Monolith',
        "Lion's Eye Diamond",
        'Mana Vault',
        "Mishra's Workshop",
        'Mox Amber',
        'Mox Diamond',
        'Mox Opal',
        "Serra's Sanctum",
    ];

    /**
     * The attributes that should be cast to native types.
     *
     * @var array
     */
    protected $casts = [
        'reserved' => 'boolean',
        'game_changer' => 'boolean',
        'mld' => 'boolean',
        'layout' => ScryfallCardLayout::class,
        'lang' => ScryfallLang::class,
        'cmc' => 'float',
        'edhrec_rank' => 'integer',
    ];

    /**
     * Get all legality entries for this oracle card.
     *
     * Formats where the card is not legal have no row — absence means not legal.
     */
    public function legalities(): HasMany
    {
        return $this->hasMany(OracleCardLegality::class, 'oracle_card_id');
    }

    /**
     * Get all default versions of this oracle card.
     */
    public function defaults(): HasMany
    {
        return $this->hasMany(DefaultCard::class, 'oracle_id');
    }

    /**
     * Get the card faces (1 for single-faced cards, 2 for multi-faced).
     *
     * @return HasMany<OracleCardFace, OracleCard>
     */
    public function faces(): HasMany
    {
        return $this->hasMany(OracleCardFace::class);
    }

    /**
     * Get the rulings for this oracle card. Populated from Scryfall's
     * rulings bulk export via {@see RulingsService}.
     *
     * @return HasMany<Ruling, OracleCard>
     */
    public function rulings(): HasMany
    {
        return $this->hasMany(Ruling::class, 'oracle_card_id');
    }

    /**
     * Get the foreign-language translations of this card's name.
     * Populated from Scryfall's `all_cards` bulk export via
     * {@see TranslationsService}. Used by the search services so
     * users can find a card by any printed-language name.
     *
     * Face-level translations are exposed via {@see faceTranslations()}.
     *
     * @return HasMany<OracleCardTranslation, OracleCard>
     */
    public function translations(): HasMany
    {
        return $this->hasMany(OracleCardTranslation::class, 'oracle_card_id');
    }

    /**
     * Get the foreign-language translations of this card's face
     * names. Only populated for multi-faced layouts (transform,
     * MDFC, split, adventure, etc.) where each face has its own
     * printed name. Populated from Scryfall's `all_cards` bulk
     * export via {@see TranslationsService}.
     *
     * @return HasMany<OracleCardFaceTranslation, OracleCard>
     */
    public function faceTranslations(): HasMany
    {
        return $this->hasMany(OracleCardFaceTranslation::class, 'oracle_card_id');
    }

    /** Number words the bounded "a deck can have up to N cards named" clause spells out. */
    private const COPY_LIMIT_WORDS = [
        'two' => 2, 'three' => 3, 'four' => 4, 'five' => 5, 'six' => 6, 'seven' => 7,
        'eight' => 8, 'nine' => 9, 'ten' => 10, 'eleven' => 11, 'twelve' => 12,
    ];

    /**
     * Whether this card's oracle text contains the "a deck can have any number
     * of cards named" clause — e.g. Rat Colony, Relentless Rats, Shadowborn
     * Apostle. These cards bypass format copy limits and the singleton rule.
     *
     * Requires the `faces` relation to be loaded with the `oracle_text` column.
     * Cards with a bounded clause ("up to seven cards named Seven Dwarves") do
     * not match — {@see namedCopyLimit()} reads those.
     */
    public function hasUnlimitedCopiesRule(): bool
    {
        $this->loadMissing('faces');

        $needle = mb_strtolower("a deck can have any number of cards named {$this->name}");

        return $this->faces->contains(fn (OracleCardFace $face): bool => $face->oracle_text !== null
            && str_contains(mb_strtolower($face->oracle_text), $needle)
        );
    }

    /**
     * The card's own copy limit from a bounded "a deck can have up to seven
     * cards named Seven Dwarves" clause (Seven Dwarves 7, Nazgûl 9), or null
     * when the format's limit applies. It replaces the format's limit and the
     * singleton rule alike, so seven Seven Dwarves are fine in Commander too.
     *
     * Requires the `faces` relation to be loaded with the `oracle_text` column.
     */
    public function namedCopyLimit(): ?int
    {
        $this->loadMissing('faces');

        $pattern = '/a deck can have up to (\w+) cards named '.preg_quote(mb_strtolower($this->name), '/').'/u';
        foreach ($this->faces as $face) {
            if ($face->oracle_text !== null && preg_match($pattern, mb_strtolower($face->oracle_text), $matches) === 1) {
                return self::COPY_LIMIT_WORDS[$matches[1]] ?? (ctype_digit($matches[1]) ? (int) $matches[1] : null);
            }
        }

        return null;
    }

    /**
     * Whether this card is a Game Changer of the Permanent Fast Mana
     * category ({@see PERMANENT_FAST_MANA}). A listed card Scryfall no
     * longer marks as a Game Changer is none.
     */
    public function isPermanentFastMana(): bool
    {
        return $this->game_changer && in_array($this->name, self::PERMANENT_FAST_MANA, true);
    }

    /**
     * Whether this is a modal double-faced card whose back is a land — Bala
     * Ged Recovery, Kazandu Mammoth — and so can be played as a land even
     * though its front type line says sorcery or creature.
     *
     * Modal only: a transform card with a land back (Search for Azcanta) has
     * to flip first and is not a land drop. Requires the `faces` relation to
     * be loaded with the `type_line` column.
     */
    public function isModalLand(): bool
    {
        $this->loadMissing('faces');

        return $this->layout === ScryfallCardLayout::ModalDfc
            && $this->faces->contains(fn (OracleCardFace $face): bool => $face->face_index > 0
                && str_contains((string) $face->type_line, 'Land')
            );
    }

    /**
     * Where this card's `produced_mana` comes from, which decides how much
     * of a colour source the deck stats count it as:
     *
     *   - `ability` — the front face has its own mana ability (Llanowar
     *     Elves, Arcane Signet, Utopia Sprawl, Dark Ritual).
     *   - `token` — it only makes Treasure or Gold tokens (Smothering
     *     Tithe, Dockside Extortionist), which Scryfall reports as
     *     produced mana too.
     *   - null — it produces nothing, or only from a face it has to
     *     transform into first (Search for Azcanta).
     *
     * Reminder text is ignored: a Treasure's "(…Add one mana of any
     * color.)" is the token's ability, not the card's. Requires the
     * `faces` relation to be loaded with `face_index` and `oracle_text`.
     *
     * @return 'ability'|'token'|null
     */
    public function manaSource(): ?string
    {
        if ($this->produced_mana === null || $this->produced_mana === '') {
            return null;
        }

        $this->loadMissing('faces');
        $front = (string) preg_replace('/\([^)]*\)/', '', (string) $this->faces->firstWhere('face_index', 0)?->oracle_text);

        if (preg_match('/\badds?\b[^.]*?(\{|\bmana\b)/i', $front)) {
            return 'ability';
        }

        return preg_match('/\b(treasure|gold) tokens?\b/i', $front) ? 'token' : null;
    }

    /**
     * Restrict the query to cards that are legal (or restricted) in the given format.
     *
     * A card is considered playable when it has a legalities row for the format
     * with status `legal` or `restricted`. `banned` and missing rows are excluded.
     */
    public function scopeLegalIn(Builder $query, CardFormat $format): Builder
    {
        return $query->whereHas('legalities', function (Builder $q) use ($format): void {
            $q->where('format', $format->value)
                ->whereIn('legality', [CardLegality::Legal->value, CardLegality::Restricted->value]);
        });
    }

    /**
     * Whether any printing of this card counts as printed at `$rarity` for a
     * format's rarity rule ({@see DefaultCard::scopeTraditionalPrintingAt()}).
     * One query per call; only the command zone's few cards are asked.
     */
    public function wasPrintedAt(ScryfallRarity $rarity): bool
    {
        return $this->defaults()->traditionalPrintingAt($rarity)->exists();
    }
}
