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
    public function the_list_counts_each_number_of_the_set_as_printed_once(): void
    {
        $rows = collect(SetCompletionService::setsOf($this->user))->keyBy('code');

        $this->assertSame(['nos', 'tst'], $rows->keys()->sort()->values()->all());
        $this->assertSame(['owned' => 2, 'total' => 3], $rows['tst']['set']);
        $this->assertSame(['owned' => 3, 'total' => 6], $rows['tst']['master']);
        $this->assertNull($rows['nos']['set']);
    }

    #[Test]
    public function the_set_page_agrees_with_the_list(): void
    {
        $completion = SetCompletionService::forSet($this->user, Set::where('code', 'tst')->sole());

        $this->assertSame(['owned' => 2, 'total' => 3], $completion['progress']['set']);
        $this->assertSame(['owned' => 3, 'total' => 6], $completion['progress']['master']);
    }
}
