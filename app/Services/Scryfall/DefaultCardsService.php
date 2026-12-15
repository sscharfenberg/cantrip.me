<?php

namespace App\Services\Scryfall;

use App\Enums\Finish;
use App\Enums\Game;
use App\Enums\Scryfall\ScryfallCardLayout;
use App\Enums\Scryfall\ScryfallLang;
use App\Enums\Scryfall\ScryfallRarity;
use App\Enums\Scryfall\ScryfallRelatedComponent;
use App\Services\CardNameNormalizer;
use App\Services\FormatService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use RuntimeException;

/**
 * Handles all database operations for the default_cards table.
 *
 * This service owns the DB writes for default cards. During import, it stores
 * Scryfall URLs as-is. Path resolution to local cache is handled separately
 * by ResolveImagePathsService after ImageDownloadService has fetched images.
 *
 * Separation of concerns:
 *   - DefaultCardsService         → database (import, stores Scryfall URLs)
 *   - ImageDownloadService        → filesystem (downloading images to disk)
 *   - ResolveImagePathsService    → database (URL → local path resolution)
 *
 * Also captures `all_parts` printing-pair edges into default_card_relations
 * during the same file walk — buffered in memory throughout traversal and
 * flushed once at the end so every printing referenced by an edge has
 * already been inserted (Scryfall's bulk isn't dependency-ordered).
 *
 * Streaming strategy
 * ------------------
 * {@see ScryfallService::streamJsonl()} inflates and reads the gzipped
 * JSON Lines bulk one line at a time, so the full bulk is never
 * materialized in memory. No on-disk caching; every run re-fetches from
 * Scryfall. Tradeoff: a mid-stream abort means the next run re-fetches.
 */
class DefaultCardsService extends ScryfallService
{
    private ScryfallImageService $imageService;

    private ArtistsService $artistsService;

    private FormatService $formatService;

    private BulkdataService $bulkdataService;

    private bool $shadow = false;

    private string $defaultCardsTable = 'default_cards';

    private string $defaultCardRelationsTable = 'default_card_relations';

    /**
     * Buffered all_parts edges, flushed at the end of the file walk.
     *
     * @var array<array{source_default_card_id: string, source_set: string, related_default_card_id: string, related_name: ?string, related_type_line: ?string, component: string}>
     */
    private array $relationsBuffer = [];

    public int $relationsInserted = 0;

    public int $relationsSkippedComponent = 0;

    public int $relationsRetargeted = 0;

    public int $relationsSkippedOrphan = 0;

    /** Printings whose insert failed during the current walk. */
    private int $insertFailures = 0;

    /** The current walk's printings, to work out each set's main set once all are in. */
    private MainSetResolver $mainSet;

    public function __construct()
    {
        $this->imageService = new ScryfallImageService;
        $this->artistsService = new ArtistsService;
        $this->formatService = new FormatService;
        $this->bulkdataService = new BulkdataService;
        $this->mainSet = new MainSetResolver;
    }

    /**
     * Persist a single default card to the database.
     *
     * Maps required Scryfall fields (prices, finishes, rarity, etc.) and
     * conditionally includes optional ones (oracle_id, layout, artist_id).
     * Image URLs are stored as Scryfall URLs; resolution to local paths
     * happens later via ResolveImagePathsService.
     *
     * @param  array  $card  A single card object from the default_cards bulk JSON.
     */
    private function insertCard(array $card): void
    {
        $context = "printing {$card['id']}";
        $cardImages = $this->imageService->getCardImages($card);
        $flavorName = self::flavorNameOf($card);
        // non nullable values
        $arr = [
            'id' => $card['id'],
            'name' => $card['name'],
            'searchable_name' => CardNameNormalizer::normalize($card['name']),
            'flavor_name' => $flavorName,
            'searchable_flavor_name' => $flavorName === null ? null : CardNameNormalizer::normalize($flavorName),
            'collector_number' => $card['collector_number'],
            'lang' => self::knownEnumValue(ScryfallLang::class, $card['lang'], $context),
            'card_image_0' => $cardImages['card_image_0'],
            'card_image_1' => $cardImages['card_image_1'],
            'art_crop' => $this->imageService->getArtCrop($card),
            'finishes' => Finish::fromScryfallArray($card['finishes']),
            'games' => Game::fromScryfallArray($card['games']),
            'price_usd' => $card['prices']['usd'] ?? null,
            'price_usd_foil' => $card['prices']['usd_foil'] ?? null,
            'price_usd_etched' => $card['prices']['usd_etched'] ?? null,
            'price_eur' => $card['prices']['eur'] ?? null,
            'price_eur_foil' => $card['prices']['eur_foil'] ?? null,
            'price_eur_etched' => $card['prices']['eur_etched'] ?? null,
            'digital' => $card['digital'],
            'rarity' => self::knownEnumValue(ScryfallRarity::class, $card['rarity'], $context),
            'set_id' => $card['set_id'],
            'artist_id' => $this->artistsService->resolveArtistId($card['artist'] ?? null),
        ];
        // nullable values
        if (array_key_exists('oracle_id', $card) && $card['oracle_id'] !== null) {
            $arr['oracle_id'] = $card['oracle_id'];
        } elseif (isset($card['card_faces'][0]['oracle_id'])) {
            // Reversible cards (layout=reversible_card) ship a NULL top-level
            // oracle_id from Scryfall — each face carries its own. Fall back
            // to face[0]'s oracle so the printing stays joinable in any query
            // gated by oracle_id (notably the deck card-add search, which
            // applies legality + color identity on oracle_cards and would
            // otherwise drop these printings entirely).
            $arr['oracle_id'] = $card['card_faces'][0]['oracle_id'];
        }
        if (array_key_exists('layout', $card)) {
            $arr['layout'] = self::knownEnumValue(ScryfallCardLayout::class, $card['layout'], $context);
        }
        // insert into db
        try {
            DB::table($this->defaultCardsTable)->insert($arr);
        } catch (\Exception $e) {
            $this->insertFailures++;
            Log::channel('scryfall')->error('error inserting DefaultCard ['.strtoupper($card['set']).'] '.$card['name'].': '.$e->getMessage());
            Log::channel('scryfall')->error($e->getTraceAsString());
        }
    }

    /**
     * The name printed on the printing beside the card's own — Scryfall's
     * `flavor_name`, "Mermaid's Pendant" on Secret Lair's Wedding Ring — or
     * null where it has none. A double-faced or reversible printing carries
     * one per face; they are joined like the card's face names, a face
     * without one by its own name ("Chucky // Kardur, Doomscourge").
     *
     * @param  array<string, mixed>  $card  A single card object from the bulk JSON.
     */
    private static function flavorNameOf(array $card): ?string
    {
        $text = fn (mixed $value): ?string => is_string($value) && trim($value) !== '' ? trim($value) : null;

        $flavorName = $text($card['flavor_name'] ?? null);
        if ($flavorName === null) {
            $faces = array_values(array_filter(is_array($card['card_faces'] ?? null) ? $card['card_faces'] : [], 'is_array'));
            $flavorNames = array_map(fn (array $face): ?string => $text($face['flavor_name'] ?? null), $faces);
            if (array_filter($flavorNames) === []) {
                return null;
            }
            $flavorName = implode(' // ', array_map(
                fn (array $face, ?string $flavor): string => $flavor ?? (string) $text($face['name'] ?? null),
                $faces,
                $flavorNames,
            ));
        }

        // The column's width, like the card's own name: a longer one would
        // fail the printing's insert, and with it the whole step.
        return mb_substr($flavorName, 0, 160);
    }

    /**
     * Buffer a card's `all_parts` edges as default_card_relations rows.
     *
     * Skips entries with an unknown `component` value (Scryfall could
     * theoretically add a fifth) and self-references (Scryfall sometimes
     * lists the source itself as a `combo_piece`).
     *
     * The related card's display `name` is captured alongside the FK so
     * {@see flushRelationsBuffer()} can re-target orphan edges (where
     * Scryfall's all_parts.id points at a printing not in default_cards)
     * to a valid printing of the same oracle.
     *
     * Periodic mid-walk flushing is deliberately NOT done — a relation
     * row whose related_id sits later in the bulk would FK-fail if
     * flushed before its target card was inserted. The buffer is large —
     * about 155k edges, ~170 MB measured, the UUID and name strings
     * dominating — and freed after the single end-of-walk flush.
     *
     * @param  array  $card  A single card object from the bulk JSON.
     */
    private function bufferRelations(array $card): void
    {
        if (! isset($card['all_parts']) || ! is_array($card['all_parts'])) {
            return;
        }

        foreach ($card['all_parts'] as $part) {
            $component = ScryfallRelatedComponent::tryFrom($part['component'] ?? '');
            if ($component === null) {
                $this->relationsSkippedComponent++;

                continue;
            }
            $relatedId = $part['id'] ?? null;
            if ($relatedId === null || $relatedId === $card['id']) {
                continue;
            }
            $this->relationsBuffer[] = [
                'source_default_card_id' => $card['id'],
                'source_set' => $card['set'] ?? '',
                'related_default_card_id' => $relatedId,
                'related_name' => $part['name'] ?? null,
                'related_type_line' => $part['type_line'] ?? null,
                'component' => $component->value,
            ];
        }
    }

    /**
     * Resolve buffered edges and bulk-insert in chunks, then clear the buffer.
     *
     * Chunked to stay under the 65 535-placeholder ceiling per prepared
     * statement (3 columns × 5 000 rows = 15 000 placeholders, comfortable
     * headroom). `insertOrIgnore` drops duplicate composite keys (Scryfall
     * sometimes emits the same edge twice across reprints).
     *
     * Orphan re-targeting: Scryfall emits ~2 000 edges per bulk where
     * `all_parts.id` points at a printing not in default_cards (foreign-
     * language UUID, excluded layout, printing variant Scryfall didn't pick
     * for the bulk, etc.). Rather than drop these silently like the old
     * live flow did via FK-violation-as-IGNORE, we re-target them to a
     * valid printing of the same card, found by the related card's name
     * and type line (captured by {@see bufferRelations()}) and, where a
     * name has several cards behind it, the source card's set — see
     * {@see RelationRetargeter}. Edges with no printing of the related
     * card in default_cards, or no single right one, are dropped.
     */
    private function flushRelationsBuffer(): void
    {
        if (empty($this->relationsBuffer)) {
            return;
        }

        $validIds = array_flip(
            DB::table($this->defaultCardsTable)->pluck('id')->all()
        );

        $retargeter = null;
        $resolved = [];
        $retargeted = 0;
        $dropped = 0;
        foreach ($this->relationsBuffer as $edge) {
            // The source is always the card we just inserted, so it must
            // be in default_cards — defensive check, shouldn't fire.
            if (! isset($validIds[$edge['source_default_card_id']])) {
                $dropped++;

                continue;
            }
            $relatedId = $edge['related_default_card_id'];
            if (! isset($validIds[$relatedId])) {
                $retargeter ??= $this->buildRetargeter();
                $newId = $retargeter->retarget($edge['related_name'], $edge['related_type_line'], $edge['source_set']);
                if ($newId === null) {
                    $dropped++;

                    continue;
                }
                $relatedId = $newId;
                $retargeted++;
            }
            $resolved[] = [
                'source_default_card_id' => $edge['source_default_card_id'],
                'related_default_card_id' => $relatedId,
                'component' => $edge['component'],
            ];
        }
        $this->relationsRetargeted += $retargeted;
        $this->relationsSkippedOrphan += $dropped;
        // Mirror to the process-local stats bag so UpdateEverything can
        // surface these in its end-of-run summary.
        ScryfallRunStats::$relationsRetargeted += $retargeted;
        ScryfallRunStats::$relationsSkippedOrphan += $dropped;
        if ($retargeted > 0) {
            Log::channel('scryfall')->notice("re-targeted $retargeted orphan default_card_relations edges to default printings of the same oracle.");
        }
        if ($dropped > 0) {
            Log::channel('scryfall')->notice("dropped $dropped default_card_relations edges (no printing of the related card in default_cards, or no single right one).");
        }

        foreach (array_chunk($resolved, 5000) as $chunk) {
            $this->relationsInserted += DB::table($this->defaultCardRelationsTable)->insertOrIgnore($chunk);
        }
        $this->relationsBuffer = [];
    }

    /**
     * The candidates for re-targeting orphan edges: one row per oracle and
     * set, with that set's lowest-id printing of it. Built on the first
     * orphan only. Sets are left-joined so a printing whose set row is
     * missing (a set Scryfall added after the sets step ran) stays a
     * candidate, just without a set to match on. The id is compared as text
     * because Postgres has no MIN() over uuids.
     */
    private function buildRetargeter(): RelationRetargeter
    {
        $oracleCardsTable = $this->tableName('oracle_cards', $this->shadow);
        $setsTable = $this->tableName('sets', $this->shadow);

        return new RelationRetargeter(
            DB::table("$oracleCardsTable as oc")
                ->join("{$this->defaultCardsTable} as dc", 'dc.oracle_id', '=', 'oc.id')
                ->leftJoin("$setsTable as s", 's.id', '=', 'dc.set_id')
                ->select('oc.id as oracle_id', 'oc.searchable_name', 'oc.type_line', DB::raw("COALESCE(s.code, '') as set_code"), DB::raw('MIN(CAST(dc.id AS TEXT)) as default_card_id'))
                ->groupBy('oc.id', 'oc.searchable_name', 'oc.type_line', 's.code')
                ->get()
        );
    }

    /**
     * Stream-parse the bulk JSON directly from Scryfall and insert each
     * card. Card edges (all_parts → default_card_relations) are buffered
     * during the walk and flushed once at the end so FK constraints hold
     * without a dependency-ordered traversal.
     *
     * The gzipped JSONL bulk is read one line at a time — no on-disk file,
     * no full-response materialization in PHP memory.
     */
    private function traverseJson(string $downloadUri): void
    {
        $start = now();
        $this->insertFailures = 0;
        $this->mainSet = new MainSetResolver;
        Log::channel('scryfall')->notice("begin streaming default_cards bulk from '$downloadUri'.");
        $count = $this->streamJsonl($downloadUri, function (array $card): void {
            $this->insertCard($card);
            $this->bufferRelations($card);
            $this->mainSet->add($card);
        });
        // A printing that failed to insert is missing from the dataset: fail
        // the step rather than swap in a partial one and report success.
        if ($this->insertFailures > 0) {
            throw new RuntimeException("{$this->insertFailures} of {$count} printings could not be inserted — see the scryfall log.");
        }
        $this->flushRelationsBuffer();
        $this->markMainSetPrintings();
        ScryfallRunStats::$relationsSkippedComponent += $this->relationsSkippedComponent;
        $ms = $start->diffInMilliseconds(now());
        $numCards = number_format($count, 0, ',', '.');
        $numRelations = number_format($this->relationsInserted, 0, ',', '.');
        $numSkipped = number_format($this->relationsSkippedComponent, 0, ',', '.');
        Log::channel('scryfall')->notice("finished inserting $numCards cards and $numRelations relations into database in ".$this->formatService->formatMs($ms)." (skipped $numSkipped relations for unknown component).");
    }

    /**
     * Mark the printings that are part of their set's main set
     * ({@see MainSetResolver}), now that every printing of every set is in;
     * the sets step ran before, so each set's printed size and type are
     * there to read.
     */
    private function markMainSetPrintings(): void
    {
        $sets = DB::table($this->tableName('sets', $this->shadow))
            ->get(['id', 'printed_size', 'set_type'])
            ->mapWithKeys(fn (object $set): array => [(string) $set->id => ['printed_size' => (int) $set->printed_size, 'set_type' => (string) $set->set_type]])
            ->all();
        $ids = $this->mainSet->mainPrintingIds($sets);
        foreach (array_chunk($ids, 1000) as $chunk) {
            DB::table($this->defaultCardsTable)->whereIn('id', $chunk)->update(['main_set' => true]);
        }
        $this->mainSet = new MainSetResolver;
        Log::channel('scryfall')->notice('marked '.number_format(count($ids), 0, ',', '.').' printings as part of their main set.');
    }

    /**
     * Run a full default-cards import from Scryfall.
     *
     * Resolves the `default_cards` download URI from bulk_data(__shadow),
     * truncates the existing live data (or skips in shadow mode where the
     * orchestrator pre-created empty shadows), and stream-parses every
     * card from the live Scryfall CDN.
     *
     * In shadow mode: rows go into default_cards__shadow,
     * default_card_relations__shadow, and artists__shadow (via the
     * delegated {@see ArtistsService::useTarget()} switch).
     */
    public function updateAllCards(bool $shadow = false): void
    {
        $this->refuseLiveImport($shadow, 'scryfall:default_cards');
        $this->shadow = $shadow;
        $this->defaultCardsTable = $this->tableName('default_cards', $shadow);
        $this->defaultCardRelationsTable = $this->tableName('default_card_relations', $shadow);
        $this->artistsService->useTarget($shadow);

        $downloadUri = $this->bulkdataService->downloadUri('default_cards', $shadow);
        $this->traverseJson($downloadUri);
    }
}
