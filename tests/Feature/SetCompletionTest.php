<?php

namespace Tests\Feature;

use App\Models\Set;
use App\Services\SetCompletionService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Set completion ({@see SetCompletionService}) on {@see BuildsSetCompletionFixture}'s sets.
 */
class SetCompletionTest extends TestCase
{
    use BuildsSetCompletionFixture;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->buildSetCompletionFixture();
    }

    #[Test]
    public function the_list_holds_every_paper_set_the_user_owns_a_card_of(): void
    {
        $this->assertSame([
            [
                'code' => 'nos',
                'name' => 'No Size Set',
                'path' => '/storage/set/nos.svg',
                'set_type' => 'promo',
                'released_at' => '2020-01-01',
                'set' => null,
                'master' => ['owned' => 1, 'total' => 2],
            ],
            [
                'code' => 'tst',
                'name' => 'Test Set',
                'path' => '/storage/set/tst.svg',
                'set_type' => 'expansion',
                'released_at' => '2020-01-01',
                'set' => ['owned' => 2, 'total' => 3],
                'master' => ['owned' => 3, 'total' => 6],
            ],
        ], SetCompletionService::setsOf($this->user));
    }

    #[Test]
    public function a_set_page_lists_each_printing_with_the_users_copies(): void
    {
        $completion = SetCompletionService::forSet($this->user, Set::where('code', 'tst')->sole());

        $this->assertSame(['owned' => 2, 'total' => 3], $completion['progress']['set']);
        $this->assertSame(['owned' => 3, 'total' => 6], $completion['progress']['master']);
        $this->assertSame(3, $completion['set']['printed_size']);
        $this->assertSame(
            [
                ['1', 2, 0, true, false],
                ['2', 0, 0, true, true],
                ['3a', 0, 0, true, false],
                ['3b', 1, 0, true, false],
                ['4', 0, 1, false, false],
                ['★2', 1, 0, false, false],
            ],
            array_map(fn (array $printing): array => [
                $printing['collector_number'],
                $printing['owned'],
                $printing['proxies'],
                $printing['in_set'],
                $printing['missing_in_set'],
            ], $completion['printings']),
        );
    }

    #[Test]
    public function the_missing_cards_download_as_a_card_list(): void
    {
        $this->actingAs($this->user);

        $this->get('/collection/sets/tst/missing')
            ->assertOk()
            ->assertHeader('Content-Disposition', 'attachment; filename="tst-missing-set.txt"')
            ->assertSeeText("1 Llanowar Elves (TST) 2\n", false);
        $this->assertSame(
            "1 Llanowar Elves (TST) 2\n1 Llanowar Elves (TST) 3a\n1 Llanowar Elves (TST) 4\n",
            $this->get('/collection/sets/tst/missing?view=master')->getContent(),
        );
        $this->assertSame(
            "1 Llanowar Elves (NOS) 1\n",
            $this->get('/collection/sets/nos/missing?view=set')->getContent(),
            'a set without a printed size lists its master set',
        );
        $this->get('/collection/sets/tst/missing?view=everything')->assertSessionHasErrors('view');
    }

    #[Test]
    public function the_pages_render_for_the_signed_in_user(): void
    {
        $this->actingAs($this->user);

        $this->get('/collection/sets')
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->component('Collection/Sets/SetsPage')
                ->has('sets', 2)
                ->where('sets.1.code', 'tst')
            );
        $this->get('/collection/sets/tst')
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->component('Collection/Sets/SetPage')
                ->where('set.code', 'tst')
                ->where('progress.set.owned', 2)
                ->has('printings', 6)
            );
        $this->get('/collection/sets/emp')
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('progress.set', ['owned' => 0, 'total' => 1])
            );
    }

    #[Test]
    public function a_set_without_a_completion_answers_404(): void
    {
        $this->actingAs($this->user);

        foreach (['mem', 'dig', 'xyz'] as $code) {
            $this->get("/collection/sets/{$code}")->assertNotFound();
            $this->get("/collection/sets/{$code}/missing")->assertNotFound();
        }
    }

    #[Test]
    public function a_guest_is_sent_to_sign_in(): void
    {
        $this->get('/collection/sets')->assertRedirect('/login');
        $this->get('/collection/sets/tst/missing')->assertRedirect('/login');
    }
}
