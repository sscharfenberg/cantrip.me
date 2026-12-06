<?php

namespace Tests\Unit\Services\Scryfall;

use App\Services\Scryfall\ScryfallService;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * Which URLs from Scryfall's data the sync may download: HTTPS on a
 * scryfall.io subdomain, nothing else.
 */
class ScryfallDownloadHostTest extends TestCase
{
    /**
     * @return array<string, array{string, bool}>
     */
    public static function urls(): array
    {
        return [
            'card image' => ['https://cards.scryfall.io/display/front/a/b/x.webp?1709234567', true],
            'svg' => ['https://svgs.scryfall.io/sets/abc.svg?1709234567', true],
            'bulk file' => ['https://data.scryfall.io/rulings/rulings-20261206.jsonl.gz', true],
            'host in capitals' => ['https://CARDS.Scryfall.IO/x.webp', true],
            'plain http' => ['http://cards.scryfall.io/x.webp', false],
            'the apex' => ['https://scryfall.io/x.webp', false],
            'a lookalike suffix' => ['https://evilscryfall.io/x.webp', false],
            'scryfall.io as a subdomain elsewhere' => ['https://cards.scryfall.io.evil.test/x.webp', false],
            'the api host' => ['https://api.scryfall.com/cards/x', false],
            'credentials before another host' => ['https://cards.scryfall.io@evil.test/x.webp', false],
            'a local path' => ['/card-images/abc/x.webp', false],
            'not a url' => ['', false],
        ];
    }

    #[Test]
    #[DataProvider('urls')]
    public function only_https_on_a_scryfall_io_subdomain_may_be_downloaded(string $url, bool $allowed): void
    {
        $this->assertSame($allowed, ScryfallService::isScryfallDownload($url));
    }
}
