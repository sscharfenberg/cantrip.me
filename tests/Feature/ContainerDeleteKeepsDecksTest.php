<?php

namespace Tests\Feature;

use App\Enums\CardFormat;
use App\Enums\DeckState;
use App\Models\Container;
use App\Models\Deck;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Deleting a container that is a deck's deckbox leaves the deck in place,
 * without a deckbox.
 */
class ContainerDeleteKeepsDecksTest extends TestCase
{
    use RefreshDatabase;

    #[Test]
    public function deleting_a_decks_container_keeps_the_deck_and_clears_its_container(): void
    {
        $user = User::factory()->create();
        $container = Container::create([
            'user_id' => $user->id,
            'name' => 'Deckbox',
            'type' => 'deckbox',
            'sort_order' => 1,
        ]);
        $deck = Deck::create([
            'user_id' => $user->id,
            'name' => 'Boxed Deck',
            'format' => CardFormat::Legacy->value,
            'state' => DeckState::Built->value,
            'container_id' => $container->id,
            'visibility' => 'private',
        ]);

        $this->actingAs($user)
            ->delete("/containers/{$container->id}")
            ->assertRedirect(route('containers'));

        $this->assertDatabaseMissing('containers', ['id' => $container->id]);
        $this->assertDatabaseHas('decks', ['id' => $deck->id, 'container_id' => null]);
    }
}
