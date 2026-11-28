<?php

declare(strict_types=1);

namespace App\Tests\Unit\Catalog\Application\Intro;

use App\Catalog\Application\Intro\AudioFingerprint;
use App\Catalog\Application\Intro\IntroAudioExtractorInterface;
use App\Catalog\Application\Intro\IntroDetector;
use PHPUnit\Framework\TestCase;

final class ShortStingSafetyTest extends TestCase
{
    public function testPeerConsensusDoesNotPromoteBriefStingsOrEndingCreditsToAnIntro(): void
    {
        $sting = self::words(40, 'sting');
        $credits = self::words(180, 'credits');
        $audio = [];
        $sources = [];
        for ($episode = 1; $episode <= 6; ++$episode) {
            $id = 'episode-' . $episode;
            $words = self::words(1400, $id);
            array_splice($words, 100 + $episode * 25, 40, $sting);
            array_splice($words, 400 + $episode * 15, 40, $sting);
            array_splice($words, 800, 40, $sting);
            array_splice($words, 1220, 180, $credits);
            $audio[$id] = $words;
            $sources[] = [
                'linkId' => $id,
                'episodeId' => $id,
                'fileId' => $id,
                'fileHash' => $id,
                'path' => $id,
                'durationMs' => 180_000,
                'audioStreamIndex' => 0,
                'sourceTimestampOrigin' => 0.0,
                'chapters' => [],
            ];
        }
        $extractor = $this->createStub(IntroAudioExtractorInterface::class);
        $extractor->method('extract')->willReturnCallback(
            static fn (string $path): AudioFingerprint => new AudioFingerprint($audio[$path], 123.8, 2200, 'test'),
        );
        $detector = new IntroDetector($extractor);
        $state = [];
        do {
            $turn = $detector->advance($sources, $state);
            $state = $turn['state'];
        } while (!$turn['complete']);

        self::assertCount(6, $turn['results']);
        foreach ($turn['results'] as $decision) {
            self::assertNull($decision);
        }
    }

    /** @return list<int> */
    private static function words(int $count, string $seed): array
    {
        $words = [];
        for ($index = 0; $index < $count; ++$index) {
            $words[] = crc32($seed . ':' . $index);
        }
        return $words;
    }
}
