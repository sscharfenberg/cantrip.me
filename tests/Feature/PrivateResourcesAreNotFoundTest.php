<?php

namespace Tests\Feature;

use App\Enums\CardFormat;
use App\Enums\ContainerVisibility;
use App\Enums\DeckState;
use App\Models\CardStack;
use App\Models\Container;
use App\Models\Deck;
use App\Models\DefaultCard;
use App\Models\OracleCard;
use App\Models\Set;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Another user's private deck, container or card stack answers 404 on
 * every route — no 403 confirms that it exists. A public one keeps its
 * owner-only pages behind a 403, and the owner sees everything.
 */
class PrivateResourcesAreNotFoundTest extends TestCase
{
    use RefreshDatabase;

    #[Test]
    public function a_private_deck_is_not_found_for_anyone_but_its_owner(): void
    {
        $owner = User::factory()->create();
        $deck = $this->deck($owner, ContainerVisibility::Private);

        $this->actingAs(User::factory()->create())->get("/decks/{$deck->id}/edit")->assertNotFound();
        $this->actingAs(User::factory()->create())->getJson("/api/decks/{$deck->id}/card-search/oracle?q=bolt")->assertNotFound();
        $this->actingAs($owner)->get("/decks/{$deck->id}/edit")->assertOk();
        auth()->logout();
        $this->get("/decks/{$deck->id}")->assertNotFound();
    }

    #[Test]
    public function a_public_decks_owner_only_page_stays_forbidden(): void
    {
        $deck = $this->deck(User::factory()->create(), ContainerVisibility::Public);

        $this->actingAs(User::factory()->create())->get("/decks/{$deck->id}/edit")->assertForbidden();
        $this->get("/decks/{$deck->id}")->assertOk();
    }

    #[Test]
    public function a_private_container_is_not_found_and_a_public_ones_edit_page_is_forbidden(): void
    {
        $owner = User::factory()->create();
        $private = $this->container($owner, ContainerVisibility::Private);
        $public = $this->container($owner, ContainerVisibility::Public);
        $stranger = User::factory()->create();

        $this->actingAs($stranger)->get("/containers/{$private->id}/edit")->assertNotFound();
        $this->actingAs($stranger)->get("/containers/{$public->id}/edit")->assertForbidden();
        $this->actingAs($owner)->get("/containers/{$private->id}/edit")->assertOk();
    }

    #[Test]
    public function a_card_stack_is_found_only_by_its_owner_or_in_a_public_container(): void
    {
        $owner = User::factory()->create();
        $printing = $this->printing();
        $unsorted = $this->stack($owner, $printing, null);
        $inPrivate = $this->stack($owner, $printing, $this->container($owner, ContainerVisibility::Private));
        $inPublic = $this->stack($owner, $printing, $this->container($owner, ContainerVisibility::Public));
        $stranger = User::factory()->create();

        $this->actingAs($stranger)->getJson("/collection/cardstack/{$unsorted->id}/preview")->assertNotFound();
        $this->actingAs($stranger)->getJson("/collection/cardstack/{$inPrivate->id}/preview")->assertNotFound();
        $this->actingAs($stranger)->getJson("/collection/cardstack/{$inPublic->id}/preview")->assertOk();
        $this->actingAs($stranger)->get("/collection/cardstack/{$inPublic->id}/edit")->assertForbidden();
        $this->actingAs($owner)->getJson("/collection/cardstack/{$inPrivate->id}/preview")->assertOk();
    }

    #[Test]
    public function a_malformed_id_is_not_found(): void
    {
        $this->actingAs(User::factory()->create())->get('/decks/not-a-uuid/edit')->assertNotFound();
        $this->get('/containers/not-a-uuid')->assertNotFound();
    }

    private function deck(User $user, ContainerVisibility $visibility): Deck
    {
        return Deck::create([
            'user_id' => $user->id,
            'name' => 'Burn',
            'format' => CardFormat::Legacy->value,
            'state' => DeckState::Planned->value,
            'visibility' => $visibility->value,
        ]);
    }

    private function container(User $user, ContainerVisibility $visibility): Container
    {
        return Container::create([
            'user_id' => $user->id,
            'name' => 'Binder '.Str::random(4),
            'type' => 'binder',
            'sort_order' => 1,
            'visibility' => $visibility->value,
        ]);
    }

    private function stack(User $user, DefaultCard $printing, ?Container $container): CardStack
    {
        return CardStack::create([
            'user_id' => $user->id,
            'default_card_id' => $printing->id,
            'container_id' => $container?->id,
            'amount' => 1,
            'finish' => 1,
            'language' => 'en',
        ]);
    }

    private function printing(): DefaultCard
    {
        $oracle = OracleCard::create([
            'id' => (string) Str::uuid(),
            'name' => 'Sol Ring',
            'searchable_name' => 'sol ring',
            'collector_number' => '1',
            'layout' => 'normal',
            'lang' => 'en',
            'cmc' => 1,
            'color_identity' => '',
            'scryfall_uri' => 'https://example.com/sol-ring',
        ]);
        $set = Set::create([
            'id' => (string) Str::uuid(),
            'name' => 'Commander',
            'code' => 'cmd',
            'released_at' => '2011-06-17',
            'card_count' => 1,
            'set_type' => 'commander',
            'scryfall_uri' => 'https://example.com/set',
            'path' => 'cmd',
        ]);

        return DefaultCard::create([
            'id' => (string) Str::uuid(),
            'name' => 'Sol Ring',
            'searchable_name' => 'sol ring',
            'collector_number' => '1',
            'layout' => 'normal',
            'lang' => 'en',
            'finishes' => 1,
            'games' => 1,
            'rarity' => 'uncommon',
            'set_id' => $set->id,
            'oracle_id' => $oracle->id,
        ]);
    }
}
