<?php

namespace App\Models;

use App\Enums\DeckCardEventKind;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * One entry of a deck's history (DeckHistoryService).
 *
 * @property int $id
 * @property string $deck_id
 * @property string $batch_id
 * @property DeckCardEventKind $kind
 * @property string|null $oracle_card_id
 * @property string|null $card_name
 * @property int|null $quantity
 * @property array<string, mixed>|null $details
 * @property Carbon|null $created_at
 */
class DeckCardEvent extends Model
{
    public const UPDATED_AT = null;

    protected $fillable = [
        'deck_id',
        'batch_id',
        'kind',
        'oracle_card_id',
        'card_name',
        'quantity',
        'details',
        'created_at',
    ];

    protected function casts(): array
    {
        return [
            'kind' => DeckCardEventKind::class,
            'quantity' => 'integer',
            'details' => 'array',
            'created_at' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<Deck, $this>
     */
    public function deck(): BelongsTo
    {
        return $this->belongsTo(Deck::class);
    }
}
