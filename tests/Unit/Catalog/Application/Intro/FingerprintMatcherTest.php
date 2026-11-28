<?php

declare(strict_types=1);

namespace App\Tests\Unit\Catalog\Application\Intro;

use App\Catalog\Application\Intro\FingerprintMatcher;
use PHPUnit\Framework\TestCase;

final class FingerprintMatcherTest extends TestCase
{
    public function testFindsSharedAudioAtDifferentOffsetsWithSmallWordChanges(): void
    {
        $theme = self::words(200, 25);
        $changed = array_map(static fn(int $word): int => $word ^ 0x10000, $theme);
        $matches = new FingerprintMatcher()->match(
            [...self::words(65, 100), ...$theme, ...self::words(150, 200)],
            [...self::words(155, 300), ...$changed, ...self::words(150, 400)],
            123.8095238,
        );
        self::assertNotEmpty($matches);
        self::assertSame(65, $matches[0]['left']);
        self::assertSame(155, $matches[0]['right']);
        self::assertSame(200, $matches[0]['length']);
    }

    public function testRejectsSilenceShortLogosAndUnrelatedAudio(): void
    {
        $matcher = new FingerprintMatcher();
        self::assertSame([], $matcher->match(array_fill(0, 400, 42), array_fill(0, 400, 42), 123.8));
        self::assertSame([], $matcher->match(self::words(40, 1), self::words(40, 1), 123.8));
        self::assertSame([], $matcher->match(self::words(400, 1), self::words(400, 2), 123.8));
    }

    public function testIndependentLowInformationNoiseDoesNotSupplyAnAlignment(): void
    {
        $left = self::noise(500, 10);
        $right = self::noise(500, 20);

        self::assertSame([], new FingerprintMatcher()->match($left, $right, 123.8095238));
    }

    public function testNoiseAroundSharedMusicDoesNotExtendItsBoundaries(): void
    {
        $theme = self::words(200, 30);
        $matches = new FingerprintMatcher()->match(
            [...self::noise(400, 40), ...$theme, ...self::noise(400, 50)],
            [...self::noise(450, 60), ...$theme, ...self::noise(350, 70)],
            123.8095238,
        );

        self::assertNotEmpty($matches);
        self::assertEqualsWithDelta(400, $matches[0]['left'], 8);
        self::assertEqualsWithDelta(450, $matches[0]['right'], 8);
        self::assertEqualsWithDelta(600, $matches[0]['left'] + $matches[0]['length'], 8);
        self::assertEqualsWithDelta(650, $matches[0]['right'] + $matches[0]['length'], 8);
    }

    /** @return list<int> */
    private static function noise(int $count, int $seed): array
    {
        return array_map(static fn(int $word): int => 0x7fff0000 | ($word & 0xff), self::words($count, $seed));
    }

    /** @return list<int> */
    public static function words(int $count, int $seed): array
    {
        $words = [];
        for ($i = 0; $i < $count; ++$i) {
            $digest = hash('sha256', $seed . ':' . $i);
            $prefix = substr($digest, 0, 8);
            $words[] = (int) hexdec($prefix);
        }
        return $words;
    }
}
