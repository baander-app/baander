<?php

declare(strict_types=1);

namespace App\Tests\Unit\SpokenAudio\Infrastructure\Feed;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;

/** A publisher, or whoever a member names, can send anything up to 32 MiB, and a member a list of up to 4 MiB. */
final class CraftedFeedTest extends TestCase
{
    /** What PHP and the text of the document itself take; a tree of it would take 2.5 GB. */
    private const int MOST_MEBIBYTES = 200;

    /** Of the processor, however many other tests it has to do. The slowest of them takes a tenth of this. */
    private const int MOST_SECONDS = 20;

    #[DataProvider('kinds')]
    public function testItIsReadInSecondsAndWithLittleMemory(string $kind, string $outcome): void
    {
        // The measuring of coverage would take most of the time. The environment outranks the settings of Xdebug.
        $command = [PHP_BINARY, '-d', 'memory_limit=256M', '-d', 'pcov.enabled=0', dirname(__DIR__, 4) . '/Fixtures/Podcasts/crafted-feed.php', $kind];
        $child = new Process($command, env: ['XDEBUG_MODE' => 'off'], timeout: 15 * self::MOST_SECONDS);
        $child->mustRun();
        [$read, $seconds, $mebibytes] = json_decode($child->getOutput(), true, flags: JSON_THROW_ON_ERROR);

        self::assertSame($outcome, $read);
        self::assertLessThan(self::MOST_SECONDS, $seconds);
        self::assertLessThan(self::MOST_MEBIBYTES, $mebibytes);
    }

    /** @return iterable<string, array{string, string}> */
    public static function kinds(): iterable
    {
        foreach ([
            'elements in an unknown one' => '1 read',
            'elements in an entry' => '1 read',
            'elements in a title' => '1 read',
            'empty entries' => '1 read',
            'small entries' => '5000 read',
            'addresses of itself' => '1 read',
            'attributes of one tag' => '1 read',
            'attributes of a tag with another letter' => '1 read',
            'attributes of one tag in UTF-16' => '1 read',
            'attributes of one tag in UTF-7' => 'none',
            'marked texts and a mistake' => 'none',
            'entities' => '1 read',
            'entities in many texts' => '1 read',
            'mistakes' => '1 read',
            'signs of a tag' => '1 read',
            'quotes' => '1 read',
            'nested elements' => '1 read',
            'nested namespaces' => '1 read',
            'namespaces in as many levels as there may be' => '1 read',
            'links of a page' => 'none',
            'list of brackets' => 'none',
            'list of tags without an end' => 'none',
            'list of small tags' => 'none',
            'list of declarations' => 'none',
            'list of nested groups' => 'none',
            'list with a long name' => 'none',
            'list with attributes' => 'none',
            'list with attributes without an end' => 'none',
            'list with attributes without a value' => 'none',
            'list with brackets in a text' => '1 read',
            'list with entities' => '1 read',
            'list with addresses in a text' => '1 read',
        ] as $kind => $outcome) {
            yield $kind => [$kind, $outcome];
        }
    }
}
