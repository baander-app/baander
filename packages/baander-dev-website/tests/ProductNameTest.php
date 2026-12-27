<?php

declare(strict_types=1);

namespace Baander\DevWebsite\Tests;

use Baander\DevWebsite\Content\DesignDocument;
use Baander\DevWebsite\Content\ProductName;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ProductNameTest extends TestCase
{
    #[DataProvider('misspelledPages')]
    public function testTheAsciiSpellingInTextIsReportedWithTheTextAroundIt(string $body, string $place): void
    {
        self::assertSame([$place], ProductName::misspelled(self::page($body)));
    }

    /** @return iterable<string, array{string, string}> */
    public static function misspelledPages(): iterable
    {
        yield 'a paragraph' => ['<p>Point Baander at your music.</p>', 'Point Baander at your music.'];
        yield 'a heading' => ['<h1>Understanding Baander</h1>', 'Understanding Baander'];
        yield 'a possessive' => ["<p>Baander's own apps</p>", "Baander's own apps"];
        yield 'the end of a sentence' => ['<p>Removed outside Baander.</p>', 'Removed outside Baander.'];
        yield 'a compound' => ['<p>Baander-authored code</p>', 'Baander-authored code'];
        yield 'text beside code' => ['<p>Run <code>make</code> to build Baander</p>', 'to build Baander'];
        yield 'an alternative text' => ['<img src="/a.svg" alt="Topology of a Baander installation">', 'Topology of a Baander installation'];
        yield 'an accessible name' => ['<nav aria-label="Baander manual"></nav>', 'Baander manual'];
        yield 'a long text' => [
            '<p>The worker claims the intent, probes the source and starts the media role of Baander under a profile that admits it to the host.</p>',
            '…the source and starts the media role of Baander under a profile that admits it to the h…',
        ];
    }

    public function testTheTitleAndTheSearchDescriptionAreText(): void
    {
        $html = '<!DOCTYPE html><html><head><title>Concepts — Baander</title><meta name="description" content="What Baander is."></head><body></body></html>';

        self::assertSame(['Concepts — Baander', 'What Baander is.'], ProductName::misspelled($html));
    }

    #[DataProvider('permittedPages')]
    public function testCodePathsAddressesAndIdentifiersKeepTheAsciiSpelling(string $body): void
    {
        self::assertSame([], ProductName::misspelled(self::page($body)));
    }

    /** @return iterable<string, array{string}> */
    public static function permittedPages(): iterable
    {
        yield 'the product name' => ['<p>Point Bånder at your music.</p>'];
        yield 'a code span' => ['<p>The bundle is <code>Baander.app</code>.</p>'];
        yield 'a command' => ["<pre><code>app:oauth:client:create 'Baander Player'</code></pre>"];
        yield 'highlighted code' => ['<pre><code><span class="token">Baander</span></code></pre>'];
        yield 'a key' => ['<kbd>Baander</kbd>'];
        yield 'a path' => ['<p>Files go to Videos/Baander on that computer.</p>'];
        yield 'an application bundle' => ['<p>Open Baander.app on the Mac.</p>'];
        yield 'an address' => ['<p>See https://github.com/baander-app/Baander for the source.</p>'];
        yield 'a user agent' => ['<p>Requests name Baander/1.0.</p>'];
        yield 'a namespace' => ['<p>Baander\DevWebsite holds the builder.</p>'];
        yield 'a class' => ['<p>Create a BaanderClient first.</p>'];
        yield 'a header' => ['<p>Send X-Baander-Range with it.</p>'];
        yield 'a domain' => ['<p>The website is baander.app.</p>'];
        yield 'structured data' => ['<script type="application/ld+json">{"alternateName":"Baander"}</script>'];
    }

    public function testEveryOccurrenceIsReported(): void
    {
        self::assertSame(
            ['Baander and Baander', 'Baander and Baander', 'Baander again'],
            ProductName::misspelled(self::page('<p>Baander and Baander</p><p>Baander again</p>')),
        );
    }

    public function testTheRuleItselfNamesTheAsciiSpellingAsCode(): void
    {
        $writing = DesignDocument::load(dirname(__DIR__, 3), 'ui/DESIGN.md')->section(['Writing'])['html'];

        self::assertStringContainsString('<code>Baander</code>', $writing);
        self::assertSame([], ProductName::misspelled(self::page($writing)));
    }

    private static function page(string $body): string
    {
        return '<!DOCTYPE html><html lang="en"><head><title>Bånder</title></head><body>' . $body . '</body></html>';
    }
}
