<?php

namespace App\Rules;

use App\Enums\CardFormat;
use App\Models\OracleCard;
use App\Services\CommandZoneService;
use Closure;
use Illuminate\Contracts\Validation\DataAwareRule;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Support\Str;
use Illuminate\Translation\PotentiallyTranslatedString;

/**
 * Holds a command-zone pick to what the format's picker can offer, so a
 * hand-made request cannot save a command zone the picker never would.
 *
 * The picker's "Rule 0" box lets the commander (or Oathbreaker, and the
 * signature spell) be any card, legal or not, so their legality is not
 * checked here: a deck led by a card that is not legal shows it in its
 * legality panel. What the picker enforces with or without that box is:
 *
 * - **partner** (`companion_id`, the second slot): it must pair with the
 *   commander — Partner, "Partner with" its name, Partner—X, Friends forever,
 *   Doctor's companion, a Background — and come from the command zone's pool,
 *   not banned as commander ({@see CommandZoneService::isPartnerCandidate()};
 *   the partner step never searches with Rule 0). In Oathbreaker it is the
 *   partner Oathbreaker: a planeswalker that pairs with the Oathbreaker.
 * - **Oathbreaker** (`commander_id` in a format with a signature spell): a
 *   planeswalker.
 * - **signature spell**: an instant or sorcery inside the Oathbreaker's
 *   colour identity.
 * - **partner's signature spell** (`partner_signature_spell_id`): an instant
 *   or sorcery inside the partner Oathbreaker's colour identity — its own,
 *   not the pair's — and only beside a partner.
 *
 * A malformed or unknown id is left to the field's own `uuid` / `exists`
 * rules, and a slot that depends on a commander (or partner) that failed is
 * skipped.
 */
final class CommandZonePick implements DataAwareRule, ValidationRule
{
    public const COMMANDER = 'commander';

    public const PARTNER = 'partner';

    public const SIGNATURE_SPELL = 'signature_spell';

    public const PARTNER_SIGNATURE_SPELL = 'partner_signature_spell';

    /** @var array<string, mixed> */
    private array $data = [];

    /**
     * @param  self::COMMANDER|self::PARTNER|self::SIGNATURE_SPELL|self::PARTNER_SIGNATURE_SPELL  $slot
     */
    public function __construct(private readonly CardFormat $format, private readonly string $slot) {}

    /**
     * @param  array<string, mixed>  $data
     */
    public function setData(array $data): static
    {
        $this->data = $data;

        return $this;
    }

    /**
     * @param  Closure(string, ?string=): PotentiallyTranslatedString  $fail
     */
    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        $card = $this->card($value);
        if ($card === null) {
            return;
        }
        $rules = $this->format->rules();

        if ($this->slot === self::COMMANDER) {
            if ($rules->hasSignatureSpell() && ! CommandZoneService::isOathbreakerCandidate($card)) {
                $fail('validation.custom.command_zone.not_a_planeswalker')->translate();
            }

            return;
        }

        if ($this->slot === self::PARTNER_SIGNATURE_SPELL) {
            $partnerId = $this->data['companion_id'] ?? null;
            if ($partnerId === null || $partnerId === '') {
                $fail('validation.custom.command_zone.no_partner')->translate();

                return;
            }
            $partner = $this->card($partnerId);
            if ($partner !== null && ! CommandZoneService::isSignatureSpellCandidate($card, $partner->color_identity)) {
                $fail('validation.custom.command_zone.not_a_signature_spell')->translate();
            }

            return;
        }

        $commander = $this->card($this->data['commander_id'] ?? null);
        if ($commander === null) {
            return;
        }

        if ($this->slot === self::SIGNATURE_SPELL) {
            if (! CommandZoneService::isSignatureSpellCandidate($card, $commander->color_identity)) {
                $fail('validation.custom.command_zone.not_a_signature_spell')->translate();
            }

            return;
        }

        if ($rules->maxCommanders() < 2 || ! CommandZoneService::isPartnerCandidate($commander, $card, $this->format)) {
            $fail('validation.custom.command_zone.does_not_pair')->translate();
        }
    }

    /**
     * The oracle card an id names, with what the eligibility checks read:
     * its faces in order and its legality in the format.
     */
    private function card(mixed $id): ?OracleCard
    {
        if (! is_string($id) || ! Str::isUuid($id)) {
            return null;
        }

        return OracleCard::query()
            ->with([
                'faces' => fn ($q) => $q->orderBy('face_index'),
                'legalities' => fn ($q) => $q->where('format', $this->format->value),
            ])
            ->find($id);
    }
}
