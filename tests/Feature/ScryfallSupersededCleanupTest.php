<?php

namespace Tests\Feature;

use App\Console\Commands\Scryfall\UpdateEverything;
use Illuminate\Console\OutputStyle;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\Test;
use ReflectionMethod;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;
use Tests\TestCase;

/**
 * `scryfall:update` deletes superseded card images and symbol leftovers on
 * production only: staging shares those folders, and the version its swap
 * superseded may be the one production still points at.
 */
class ScryfallSupersededCleanupTest extends TestCase
{
    use RefreshDatabase;

    private const SUPERSEDED = 'tst/0b9b2f5e-0000-4000-8000-000000000001--111.jpg';

    private const PART = '.w.svg.part';

    protected function setUp(): void
    {
        parent::setUp();

        foreach (['art-crops', 'card-images', 'set', 'symbol'] as $disk) {
            Storage::fake($disk);
        }
        Storage::disk('art-crops')->put(self::SUPERSEDED, 'old');
        Storage::disk('symbol')->put(self::PART, 'half');
        Storage::disk('set')->put(self::PART, 'half');
    }

    #[Test]
    public function staging_leaves_the_shared_folders_alone(): void
    {
        $this->app->detectEnvironment(fn (): string => 'local');

        $this->assertSame(1, $this->cleanUp());
        Storage::disk('art-crops')->assertExists(self::SUPERSEDED);
        Storage::disk('symbol')->assertExists(self::PART);
        Storage::disk('set')->assertMissing(self::PART);
    }

    #[Test]
    public function production_deletes_what_the_swap_superseded(): void
    {
        $this->app->detectEnvironment(fn (): string => 'production');

        $this->assertSame(3, $this->cleanUp());
        Storage::disk('art-crops')->assertMissing(self::SUPERSEDED);
        Storage::disk('symbol')->assertMissing(self::PART);
        Storage::disk('set')->assertMissing(self::PART);
    }

    private function cleanUp(): int
    {
        $command = new UpdateEverything;
        $command->setOutput(new OutputStyle(new ArrayInput([]), new BufferedOutput));

        return (new ReflectionMethod($command, 'deleteSupersededFiles'))->invoke($command, [
            'art-crops' => ['superseded' => [self::SUPERSEDED]],
            'card-images' => ['superseded' => []],
        ]);
    }
}
