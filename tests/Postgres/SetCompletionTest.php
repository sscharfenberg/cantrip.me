<?php

namespace Tests\Postgres;

use App\Models\Set;
use App\Services\SetCompletionService;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\BuildsSetCompletionFixture;

/**
 * Set completion's slot SQL on Postgres, where it reads a collector
 * number's leading digits by regular expression — #★2 fills no slot
 * ({@see BuildsSetCompletionFixture}).
 */
class SetCompletionTest extends PostgresTestCase
{
    use BuildsSetCompletionFixture;

    protected function setUp(): void
    {
        parent::setUp();

        $this->buildSetCompletionFixture();
    }

    #[Test]
    public function the_list_counts_each_number_of_the_main_set_once(): void
    {
        $rows = collect(SetCompletionService::setsOf($this->user))->keyBy('code');

        $this->assertSame(['nos', 'tst'], $rows->keys()->sort()->values()->all());
        $this->assertSame(['owned' => 3, 'total' => 5], $rows['tst']['set']);
        $this->assertSame(['owned' => 5, 'total' => 9], $rows['tst']['master']);
        $this->assertNull($rows['nos']['set']);
        $this->assertSame(4.9, $rows['tst']['value']);
    }

    #[Test]
    public function the_set_page_agrees_with_the_list(): void
    {
        $completion = SetCompletionService::forSet($this->user, Set::where('code', 'tst')->sole());

        $this->assertSame(['owned' => 3, 'total' => 5], $completion['progress']['set']);
        $this->assertSame(['owned' => 5, 'total' => 9], $completion['progress']['master']);
    }
}
