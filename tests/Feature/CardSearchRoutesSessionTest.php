<?php

namespace Tests\Feature;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * The card searches read the signed-in user — the owned badge, the deck
 * owner's collection — and their locale, which only the `web` group's
 * session provides. A test's `actingAs` sets the user without a session, so
 * the routes themselves are checked for the group.
 */
class CardSearchRoutesSessionTest extends TestCase
{
    #[Test]
    #[DataProvider('searches')]
    public function a_card_search_runs_with_the_session(string $path): void
    {
        $route = Route::getRoutes()->match(Request::create($path));

        $this->assertContains('web', $route->gatherMiddleware());
    }

    /**
     * @return array<string, array{string}>
     */
    public static function searches(): array
    {
        return [
            'art crops' => ['/api/art-crop'],
            'card images' => ['/api/card-image'],
            'commanders' => ['/api/commander'],
            'oathbreaker cards' => ['/api/oathbreaker'],
        ];
    }
}
