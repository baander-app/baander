<?php

declare(strict_types=1);

namespace App\Tests\Unit\SpokenAudio\Infrastructure\Feed;

use App\SpokenAudio\Infrastructure\Feed\FeedLink;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class FeedLinkTest extends TestCase
{
    private string $path;

    protected function setUp(): void
    {
        $this->path = tempnam(sys_get_temp_dir(), 'page-') ?: throw new \RuntimeException('No temporary file.');
    }

    protected function tearDown(): void
    {
        unlink($this->path);
    }

    #[DataProvider('pages')]
    public function testTheFirstFeedThatAPageNamesIsFound(string $page, ?string $address): void
    {
        file_put_contents($this->path, $page);

        self::assertSame($address, FeedLink::in($this->path));
    }

    /** @return iterable<string, array{string, ?string}> */
    public static function pages(): iterable
    {
        yield 'as most pages write it' => ['<html><head><link rel="stylesheet" href="/a.css"><link rel="alternate" type="application/rss+xml" title="Havnesnak" href="/feed?a=1&amp;b=2"></head>', '/feed?a=1&b=2'];
        yield 'in another order and case' => ["<LINK HREF='https://media.baander.app/feed' TYPE='application/RSS+XML' REL='Alternate home' />", 'https://media.baander.app/feed'];
        yield 'without quotes' => ['<link rel=alternate type=application/rss+xml href=/feed>', '/feed'];
        yield 'over several lines' => ["<link\n rel=\"alternate\"\n type=\"application/rss+xml\"\n href=\"/feed\"\n>", '/feed'];
        yield 'two' => ['<link rel="alternate" type="application/rss+xml" href="/one"><link rel="alternate" type="application/rss+xml" href="/two">', '/one'];
        yield 'one in another language and one without an address' => ['<link rel="alternate" hreflang="en" href="/en"><link rel="alternate" type="application/rss+xml"><link rel="alternate" type="application/rss+xml" href="/feed">', '/feed'];
        yield 'none' => ['<html><head><title>Havnesnak</title></head></html>', null];
        yield 'nothing' => ['', null];
        yield 'a tag that never ends' => ['<link rel="alternate" type="application/rss+xml" title="' . str_repeat('x', 10_000) . '" href="/feed">', null];
    }

    public function testACraftedPageTakesNoMoreMemoryThanAnother(): void
    {
        $file = fopen($this->path, 'wb') ?: throw new \RuntimeException('The page cannot be written.');
        for ($part = 0; $part < 32; ++$part) {
            fwrite($file, str_repeat('<div>', 200_000));
        }
        fclose($file);
        memory_reset_peak_usage();
        $before = memory_get_usage();

        self::assertNull(FeedLink::in($this->path));
        self::assertLessThan(5_000_000, memory_get_peak_usage() - $before);
    }
}
