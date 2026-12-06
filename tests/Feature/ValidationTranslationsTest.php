<?php

namespace Tests\Feature;

use App\Enums\CardFormat;
use App\Http\Requests\Decks\DeckCreationRules;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * A German user never reads Laravel's English validation text: every rule
 * the framework ships has a German default, naming the same placeholders,
 * and the command zone's `different` checks say in both languages which
 * cards collide.
 */
class ValidationTranslationsTest extends TestCase
{
    use RefreshDatabase;

    #[Test]
    public function every_framework_rule_has_a_german_message_with_the_same_placeholders(): void
    {
        $english = $this->messages(require base_path('vendor/laravel/framework/src/Illuminate/Translation/lang/en/validation.php'));
        $german = $this->messages(require lang_path('de/validation.php'));

        $this->assertSame([], array_values(array_diff(array_keys($english), array_keys($german))), 'rules without a German message');
        foreach ($english as $key => $message) {
            $this->assertSame($this->placeholders($message), $this->placeholders($german[$key]), "placeholders of {$key}");
        }
    }

    #[Test]
    public function a_partner_or_spell_picked_twice_is_named_in_the_users_language(): void
    {
        $card = (string) Str::uuid();
        $data = ['format' => CardFormat::Oathbreaker->value, 'commander_id' => $card, 'companion_id' => $card, 'signature_spell_id' => $card, 'partner_signature_spell_id' => $card];

        foreach (['de' => ['Der Partner muss eine andere Karte sein.', 'Die beiden Signaturzauber müssen verschiedene Karten sein.'], 'en' => ['The partner must be a different card.', 'The two signature spells must be different cards.']] as $locale => [$partner, $spell]) {
            app()->setLocale($locale);
            $errors = Validator::make($data, DeckCreationRules::for(CardFormat::Oathbreaker))->errors();

            $this->assertContains($partner, $errors->get('companion_id'), $locale);
            $this->assertContains($spell, $errors->get('partner_signature_spell_id'), $locale);
        }
    }

    #[Test]
    public function the_same_card_in_another_case_is_still_the_same_card(): void
    {
        app()->setLocale('en');
        $card = (string) Str::uuid();
        $data = ['format' => CardFormat::Oathbreaker->value, 'commander_id' => $card, 'companion_id' => strtoupper($card), 'signature_spell_id' => strtoupper($card), 'partner_signature_spell_id' => $card];

        $errors = Validator::make($data, DeckCreationRules::for(CardFormat::Oathbreaker))->errors();

        $this->assertContains('The partner must be a different card.', $errors->get('companion_id'));
        $this->assertContains('The two signature spells must be different cards.', $errors->get('partner_signature_spell_id'));
    }

    /**
     * Every rule message, nested ones (`max.string`) flattened — without the
     * app's own `custom` messages and `attributes`.
     *
     * @param  array<string, mixed>  $lines
     * @return array<string, string>
     */
    private function messages(array $lines): array
    {
        unset($lines['custom'], $lines['attributes']);

        return collect($lines)->dot()->all();
    }

    /** @return list<string> */
    private function placeholders(string $message): array
    {
        preg_match_all('/:([a-z_]+)/i', $message, $matches);
        $names = array_values(array_unique(array_map('strtolower', $matches[1])));
        sort($names);

        return $names;
    }
}
