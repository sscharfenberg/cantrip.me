<?php

namespace App\Models;

use App\Enums\CardFormat;
use App\Enums\DeckAlertKind;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Prunable;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * A change the nightly Scryfall update made to a card in a built deck (DeckAlertService): banned
 * or unbanned in the deck's format, on or off the Game Changer list. Shown on the decks page and
 * the deck page until the owner dismisses it, and only while the card is still in the deck.
 *
 * @property string $id
 * @property string $deck_id
 * @property string $oracle_card_id
 * @property DeckAlertKind $kind
 * @property CardFormat $format
 * @property Carbon|null $created_at
 * @property Carbon|null $dismissed_at
 */
class DeckAlert extends Model
{
    use HasUuids;
    use Prunable;

    /** Days a dismissed alert is kept before `model:prune` deletes it. */
    public const int KEEP_DISMISSED_DAYS = 30;

    /** Days any alert is kept — one about a card the deck no longer holds is never shown. */
    public const int KEEP_DAYS = 180;

    public const UPDATED_AT = null;

    protected $fillable = [
        'deck_id',
        'oracle_card_id',
        'kind',
        'format',
        'dismissed_at',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'kind' => DeckAlertKind::class,
            'format' => CardFormat::class,
            'dismissed_at' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<Deck, $this>
     */
    public function deck(): BelongsTo
    {
        return $this->belongsTo(Deck::class);
    }

    /**
     * @return BelongsTo<OracleCard, $this>
     */
    public function oracleCard(): BelongsTo
    {
        return $this->belongsTo(OracleCard::class);
    }

    /**
     * Dismissed for a month, or older than half a year.
     *
     * @return Builder<DeckAlert>
     */
    public function prunable(): Builder
    {
        return static::query()
            ->where(fn (Builder $query) => $query
                ->where('dismissed_at', '<', now()->subDays(self::KEEP_DISMISSED_DAYS))
                ->orWhere('created_at', '<', now()->subDays(self::KEEP_DAYS)));
    }
}
