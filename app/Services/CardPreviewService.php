<?php

namespace App\Services;

use App\Enums\CardFormat;
use App\Enums\CardLanguage;
use App\Enums\CardLegality;
use App\Enums\Currency;
use App\Enums\Finish;
use App\Http\Controllers\Api\CardStackPreviewController;
use App\Models\CardStack;
use App\Models\DefaultCard;
use App\Models\OracleCardFace;
use App\Models\Symbol;
use App\Models\User;
use Illuminate\Database\Eloquent\Collection;

/**
 * Builds the card-level preview payload shared by the stack preview
 * endpoint and the deck-card preview endpoint.
 *
 * The returned shape mirrors the card-level fields of the
 * {@see CardStackPreviewController} response:
 * name, the printing's flavor name, images, set, artist, collector_number, single-card price for
 * the requested currency (nonfoil), the market prices of each finish in
 * both currencies, scryfall_uri, the EDHREC link and rank, each face's Oracle text with the symbols it uses,
 * and the full legalities matrix. Stack-specific extras (`amount`, `condition`,
 * `finish`, `language`, `created_at`, `updated_at`, `total_price`,
 * `claims`) live in the stack controller and are merged on top.
 */
class CardPreviewService
{
    /**
     * Build the card-level preview payload for the given default card.
     *
     * Caller is responsible for eager-loading `set`, `artist`, `oracle.faces`,
     * `oracle.legalities`, and `oracle.rulings` to avoid N+1 queries.
     *
     * @return array<string, mixed>
     */
    public static function payloadFor(DefaultCard $card, Currency $currency): array
    {
        $priceColumn = 'price_'.$currency->value;
        $priceOf = fn (string $column): ?float => $card->{$column} === null ? null : (float) $card->{$column};
        $pricesIn = fn (Currency $currency): array => [
            'nonfoil' => $priceOf('price_'.$currency->value),
            'foil' => $priceOf('price_'.$currency->value.'_foil'),
            'etched' => $priceOf('price_'.$currency->value.'_etched'),
        ];
        $oracleText = self::oracleTextOf($card);

        return [
            'name' => $card->name,
            // The name printed on this printing beside the card's own
            // ("Mermaid's Pendant" on Secret Lair's Wedding Ring), or null.
            'flavor_name' => $card->flavor_name,
            'card_image_0' => $card->card_image_0,
            'card_image_1' => $card->card_image_1,
            'set_code' => $card->set?->code,
            'set_name' => $card->set?->name,
            'set_path' => $card->set?->path,
            'collector_number' => $card->collector_number,
            'artist' => $card->artist?->name,
            'price' => (float) ($card->{$priceColumn} ?? 0),
            // The market prices, whatever the viewer's own currency:
            // Cardmarket's in euro, TCGplayer's in US dollar, one per
            // finish, null where Scryfall has none — a nonfoil-only
            // printing has no foil price, a foil-only one no nonfoil price.
            'prices' => [
                Currency::Eur->value => $pricesIn(Currency::Eur),
                Currency::Usd->value => $pricesIn(Currency::Usd),
            ],
            'scryfall_uri' => $card->oracle?->scryfall_uri,
            // The card on EDHREC, as Scryfall links it, and its popularity
            // there (1 is the most played); null where Scryfall has none.
            'edhrec_uri' => $card->oracle?->edhrec_uri,
            'edhrec_rank' => $card->oracle?->edhrec_rank,
            'produced_mana' => $card->oracle?->produced_mana
                ? str_split($card->oracle->produced_mana)
                : null,
            'is_game_changer' => (bool) $card->oracle?->game_changer,
            'is_fast_mana' => (bool) $card->oracle?->isPermanentFastMana(),
            'is_mld' => (bool) $card->oracle?->mld,
            // Each face's Oracle text, front first, by its index; a face
            // without text (a vanilla creature) is left out.
            'oracle_text' => $oracleText,
            // The symbols that text uses and the symbols table knows,
            // keyed by their notation ("{T}"): the SVG to draw and what it
            // means. A notation it does not know stays text.
            'symbols' => self::symbolsIn($oracleText),
            'legalities' => collect(CardFormat::cases())->map(function (CardFormat $format) use ($card) {
                $match = $card->oracle?->legalities->first(fn ($l) => $l->format === $format->value);

                return [
                    'format' => $format->value,
                    'legality' => $match?->legality->value ?? CardLegality::NotLegal->value,
                ];
            })->all(),
            'rulings' => $card->oracle?->rulings
                ->sortByDesc('published_at')
                ->values()
                ->map(fn ($ruling) => [
                    'source' => $ruling->source->value,
                    'published_at' => $ruling->published_at?->toDateString(),
                    'comment' => $ruling->comment,
                ])
                ->all() ?? [],
        ];
    }

    /**
     * Each face of the card that has Oracle text, front first, with its index
     * (0 the front), which names the side of a double-faced card's image.
     *
     * @return list<array{face: int, name: string, text: string}>
     */
    private static function oracleTextOf(DefaultCard $card): array
    {
        return ($card->oracle?->faces ?? collect())
            ->filter(fn (OracleCardFace $face): bool => trim((string) $face->oracle_text) !== '')
            ->sortBy('face_index')
            ->map(fn (OracleCardFace $face): array => [
                'face' => (int) $face->face_index,
                'name' => $face->name,
                'text' => (string) $face->oracle_text,
            ])
            ->values()
            ->all();
    }

    /**
     * The symbols the given texts use, as the symbols table knows them.
     *
     * @param  list<array{face: int, name: string, text: string}>  $faces
     * @return array<string, array{path: string, english: string}> Notation ("{T}") → its SVG and meaning.
     */
    private static function symbolsIn(array $faces): array
    {
        preg_match_all('/\{[^{}]+\}/u', implode("\n", array_column($faces, 'text')), $matches);
        $notations = array_values(array_unique($matches[0]));
        if ($notations === []) {
            return [];
        }

        return Symbol::query()
            ->whereIn('symbol', $notations)
            ->get(['symbol', 'path', 'english'])
            ->mapWithKeys(fn (Symbol $symbol): array => [
                $symbol->symbol => ['path' => $symbol->path, 'english' => $symbol->english],
            ])
            ->all();
    }

    /**
     * Build the viewer-collection block for the preview modal.
     *
     * Returns two lists from the viewer's own collection:
     *  - `same_printing`: the stacks the user owns whose
     *    `default_card_id` equals the previewed card.
     *  - `other_printings`: the stacks the user owns of a *different*
     *    printing of the same oracle card (same `oracle_id`, different
     *    `default_card_id`).
     *
     * One row per container and kind of copy — finish, language, proxy
     * flag — so foils, proxies and a German copy each get a row of their
     * own and the modal can mark them; stacks that differ only in
     * condition add up in one row.
     *
     * Always tied to the authenticated viewer — never to the stack
     * owner — so a viewer browsing someone else's public stack still
     * sees what they personally own. Returns empty arrays when the
     * user owns nothing relevant.
     *
     * @return array{
     *     same_printing: list<array{container_name: string|null, finish: string, language: string, proxy: bool, amount: int}>,
     *     other_printings: list<array{
     *         default_card_id: string,
     *         set_code: string|null,
     *         set_name: string|null,
     *         set_path: string|null,
     *         collector_number: string,
     *         flavor_name: string|null,
     *         card_image_0: string|null,
     *         container_name: string|null,
     *         finish: string,
     *         language: string,
     *         proxy: bool,
     *         amount: int
     *     }>
     * }
     */
    public static function collectionInfoFor(DefaultCard $card, User $user): array
    {
        $samePrinting = CardStack::query()
            ->where('user_id', $user->id)
            ->where('default_card_id', $card->id)
            ->with('container:id,name')
            ->orderBy('created_at')
            ->get()
            ->groupBy(fn (CardStack $stack): string => self::kindOf($stack))
            ->map(fn (Collection $stacks): array => [
                'container_name' => $stacks->first()->container?->name,
                ...self::copiesOf($stacks),
            ])
            ->values()
            ->all();

        $otherPrintings = [];
        if ($card->oracle_id !== null) {
            $otherPrintings = CardStack::query()
                ->where('user_id', $user->id)
                ->where('default_card_id', '!=', $card->id)
                ->whereHas('defaultCard', fn ($q) => $q->where('oracle_id', $card->oracle_id))
                ->with([
                    'container:id,name',
                    'defaultCard:id,collector_number,flavor_name,set_id,card_image_0,oracle_id',
                    'defaultCard.set:id,code,name,path',
                ])
                ->orderBy('created_at')
                ->get()
                ->groupBy(fn (CardStack $stack): string => $stack->default_card_id.'|'.self::kindOf($stack))
                ->map(function (Collection $stacks): array {
                    $stack = $stacks->first();

                    return [
                        'default_card_id' => $stack->default_card_id,
                        'set_code' => $stack->defaultCard?->set?->code,
                        'set_name' => $stack->defaultCard?->set?->name,
                        'set_path' => $stack->defaultCard?->set?->path,
                        'collector_number' => $stack->defaultCard?->collector_number ?? '',
                        'flavor_name' => $stack->defaultCard?->flavor_name,
                        'card_image_0' => $stack->defaultCard?->card_image_0,
                        'container_name' => $stack->container?->name,
                        ...self::copiesOf($stacks),
                    ];
                })
                ->values()
                ->all();
        }

        return [
            'same_printing' => $samePrinting,
            'other_printings' => $otherPrintings,
        ];
    }

    /** The container and kind of copy a stack holds — the rows of {@see collectionInfoFor}. */
    private static function kindOf(CardStack $stack): string
    {
        return implode('|', [$stack->container_id, $stack->finish?->value, $stack->language?->value, (int) $stack->proxy]);
    }

    /**
     * What a row's stacks are and how many copies they hold together.
     *
     * @param  Collection<int, CardStack>  $stacks  Stacks of one kind ({@see kindOf}).
     * @return array{finish: string, language: string, proxy: bool, amount: int}
     */
    private static function copiesOf(Collection $stacks): array
    {
        $stack = $stacks->first();

        return [
            'finish' => $stack->finish?->label() ?? Finish::Nonfoil->label(),
            'language' => $stack->language?->value ?? CardLanguage::En->value,
            'proxy' => (bool) $stack->proxy,
            'amount' => (int) $stacks->sum('amount'),
        ];
    }
}
