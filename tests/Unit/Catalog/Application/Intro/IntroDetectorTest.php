<?php

declare(strict_types=1);

namespace App\Tests\Unit\Catalog\Application\Intro;

use App\Catalog\Application\Intro\AudioFingerprint;
use App\Catalog\Application\Intro\EpisodeChapterOwnership;
use App\Catalog\Application\Intro\IntroAudioExtractorInterface;
use App\Catalog\Application\Intro\IntroDetector;
use App\Catalog\Application\Intro\IntroAudioExtractionException;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class IntroDetectorTest extends TestCase
{
    public function testNamedChapterWinsAndDoesNotSpreadToPilot(): void
    {
        $sources = [self::source('chapter'), self::source('pilot')];
        $sources[0]['chapters'] = [['title' => ' OPENING ', 'start' => 490.0, 'end' => 580.0]];
        $sources[0]['durationMs'] = 600_000;
        $result = $this->detect($sources);
        self::assertSame(['source' => 'chapter', 'startMs' => 490_000, 'endMs' => 580_000], $result['chapter']);
        self::assertArrayNotHasKey('pilot', $result);
    }

    public function testSharedFileNeedsIndependentOwnershipEvenForOnlyNamedChapter(): void
    {
        $a = self::source('a');
        $b = self::source('b');
        $a['fileId'] = $b['fileId'] = 'shared';
        $a['chapters'] = $b['chapters'] = [['title' => 'Opening', 'start' => 90.0, 'end' => 120.0]];
        self::assertSame([], $this->detect([$a, $b]));
        $a['ownershipRanges'] = $b['ownershipRanges'] = [['episodeId' => 'a', 'startMs' => 0, 'endMs' => 80_000], ['episodeId' => 'b', 'startMs' => 80_000, 'endMs' => 180_000]];
        $result = $this->detect([$a, $b]);
        self::assertArrayNotHasKey('a', $result);
        self::assertSame(['source' => 'chapter', 'startMs' => 90_000, 'endMs' => 120_000], $result['b']);
    }

    public function testFingerprintMissesAndExtractionFailuresHaveDifferentPublicationMeaning(): void
    {
        $extractor = $this->createStub(IntroAudioExtractorInterface::class);
        $extractor->method('extract')->willThrowException(new IntroAudioExtractionException('Decode failed.'));
        $source = self::source('failed');
        $source['audioStreamIndex'] = 1;
        $detector = new IntroDetector($extractor);
        $first = $detector->advance([$source]);
        self::assertFalse($first['complete']);
        self::assertSame([], $detector->advance([$source], $first['state'])['results']);
        self::assertSame([], $this->detect([self::source('none')]));
        $silent = self::source('silent');
        $silent['audioStreamIndex'] = 1;
        $decoded = $this->createStub(IntroAudioExtractorInterface::class);
        $decoded->method('extract')->willReturn(new AudioFingerprint([], 123.8, 2200, 'test'));
        self::assertSame(['silent' => null], $this->detect([$silent], $decoded));
    }

    public function testAlternateEditionsOfOneEpisodeCannotProvideIndependentSupport(): void
    {
        $a = self::source('a');
        $b = self::source('b');
        $a['episodeId'] = $b['episodeId'] = 'episode';
        $a['audioStreamIndex'] = $b['audioStreamIndex'] = 1;
        $extractor = $this->createStub(IntroAudioExtractorInterface::class);
        $extractor->method('extract')->willReturn(new AudioFingerprint(FingerprintMatcherTest::words(500, 1), 123.8, 2200, 'test'));
        self::assertSame(['a' => null, 'b' => null], $this->detect([$a, $b], $extractor));
    }

    public function testCheckpointLimitsExtractionToOneWindowAndSurvivesJsonRoundTrip(): void
    {
        $source = self::source('episode');
        $source['durationMs'] = 400_000;
        $source['audioStreamIndex'] = 1;
        $extractor = $this->createMock(IntroAudioExtractorInterface::class);
        $extractor->expects(self::once())->method('extract')->with('episode', 1, 0, 180_000, 0.0, null)->willReturn(new AudioFingerprint([], 123.8, 2200, 'test'));
        $turn = new IntroDetector($extractor)->advance([$source]);
        self::assertFalse($turn['complete']);
        self::assertSame(60_000, json_decode(json_encode($turn['state'], JSON_THROW_ON_ERROR), true, flags: JSON_THROW_ON_ERROR)['offset']);
    }

    public function testFingerprintFindsDelayedThemeAndLeavesUnrelatedPilotEmpty(): void
    {
        $theme = FingerprintMatcherTest::words(220, 1);
        $audio = [
            'a' => [...FingerprintMatcherTest::words(100, 20), ...$theme, ...FingerprintMatcherTest::words(700, 21)],
            'b' => [...FingerprintMatcherTest::words(350, 22), ...$theme, ...FingerprintMatcherTest::words(450, 23)],
            'pilot' => FingerprintMatcherTest::words(1020, 24),
        ];
        $sources = array_map(self::source(...), ['a', 'b', 'pilot']);
        foreach ($sources as &$source) {
            $source['audioStreamIndex'] = 0;
        }
        unset($source);
        $extractor = $this->createStub(IntroAudioExtractorInterface::class);
        $extractor->method('extract')->willReturnCallback(static fn(string $path): AudioFingerprint => new AudioFingerprint($audio[$path], 123.8, 2200, 'test'));
        $results = $this->detect($sources, $extractor);
        self::assertSame('fingerprint', $results['a']['source']);
        self::assertSame(13_480, $results['a']['startMs']);
        self::assertSame(44_430, $results['b']['startMs']);
        self::assertNull($results['pilot']);
    }

    public function testFingerprintFindsTheSameThemeTwoToFiveMinutesIntoDifferentEpisodes(): void
    {
        $starts = ['two-minutes' => 120_000, 'crosses-window' => 170_000, 'five-minutes' => 300_000];
        $stepMs = 125;
        $durationMs = 600_000;
        $theme = FingerprintMatcherTest::words(240, 73);
        $audio = [];
        $sources = [];
        foreach ($starts as $id => $startMs) {
            $source = self::source($id);
            $source['audioStreamIndex'] = 0;
            $source['durationMs'] = $durationMs;
            $sources[] = $source;
            $words = FingerprintMatcherTest::words(intdiv($durationMs, $stepMs), $startMs);
            array_splice($words, intdiv($startMs, $stepMs), count($theme), $theme);
            $audio[$id] = $words;
        }

        $extractor = $this->createStub(IntroAudioExtractorInterface::class);
        $extractor->method('extract')->willReturnCallback(
            static fn (string $path, int $stream, int $offsetMs, int $lengthMs): AudioFingerprint => new AudioFingerprint(
                array_slice($audio[$path], intdiv($offsetMs, $stepMs), intdiv($lengthMs, $stepMs)),
                $stepMs,
                0,
                'test',
            ),
        );
        $results = $this->detect($sources, $extractor);
        foreach ($starts as $id => $startMs) {
            self::assertSame('fingerprint', $results[$id]['source']);
            self::assertEqualsWithDelta($startMs, $results[$id]['startMs'], 2000);
            self::assertEqualsWithDelta($startMs + 30_000, $results[$id]['endMs'], 2000);
        }
    }

    public function testSameThemeInOpeningAndCreditsUsesUniqueEarlierOccurrence(): void
    {
        $theme = FingerprintMatcherTest::words(150, 1);
        $audio = [
            'a' => [...FingerprintMatcherTest::words(100, 20), ...$theme, ...FingerprintMatcherTest::words(550, 21), ...$theme, ...FingerprintMatcherTest::words(100, 22)],
            'b' => [...FingerprintMatcherTest::words(300, 23), ...$theme, ...FingerprintMatcherTest::words(350, 24), ...$theme, ...FingerprintMatcherTest::words(100, 25)],
        ];
        $sources = array_map(self::source(...), ['a', 'b']);
        foreach ($sources as &$source) {
            $source['audioStreamIndex'] = 0;
        }
        unset($source);
        $extractor = $this->createStub(IntroAudioExtractorInterface::class);
        $extractor->method('extract')->willReturnCallback(static fn(string $path): AudioFingerprint => new AudioFingerprint($audio[$path], 123.8, 2200, 'test'));
        $results = $this->detect($sources, $extractor);
        self::assertSame(13_480, $results['a']['startMs']);
        self::assertSame(38_240, $results['b']['startMs']);
    }

    public function testUniqueSupportedLateIntroIsNotDiscardedByTheEpisodeMidpoint(): void
    {
        $theme = FingerprintMatcherTest::words(180, 1);
        $audio = [
            'a' => [...FingerprintMatcherTest::words(850, 20), ...$theme, ...FingerprintMatcherTest::words(200, 21)],
            'b' => [...FingerprintMatcherTest::words(900, 22), ...$theme, ...FingerprintMatcherTest::words(150, 23)],
        ];
        $sources = array_map(self::source(...), ['a', 'b']);
        foreach ($sources as &$source) {
            $source['audioStreamIndex'] = 0;
        }
        unset($source);
        $extractor = $this->createStub(IntroAudioExtractorInterface::class);
        $extractor->method('extract')->willReturnCallback(static fn(string $path): AudioFingerprint => new AudioFingerprint($audio[$path], 123.8, 2200, 'test'));
        $results = $this->detect($sources, $extractor);
        self::assertSame(106_330, $results['a']['startMs']);
        self::assertSame(112_520, $results['b']['startMs']);
    }

    public function testEpisodeChapterEvidenceAttributesTheOnlyOpeningToTheSecondEpisode(): void
    {
        $a = self::source('a');
        $b = self::source('b');
        $a['fileId'] = $b['fileId'] = 'shared';
        $a['chapters'] = $b['chapters'] = [
            ['title' => 'S01E01', 'start' => 0.0, 'end' => 10.0],
            ['title' => 'S01E02', 'start' => 80.0, 'end' => 90.0],
            ['title' => 'Opening', 'start' => 90.0, 'end' => 120.0],
        ];
        $ranges = new EpisodeChapterOwnership()->resolve($a['chapters'], [
            ['episodeId' => 'b', 'seasonNumber' => 1, 'episodeNumber' => 2],
            ['episodeId' => 'a', 'seasonNumber' => 1, 'episodeNumber' => 1],
        ], 180_000);
        $a['ownershipRanges'] = $b['ownershipRanges'] = $ranges;
        self::assertSame([
            'b' => ['source' => 'chapter', 'startMs' => 90_000, 'endMs' => 120_000],
        ], $this->detect([$a, $b]));
    }

    public function testAWindowKeyIsA128BitDigestOfTheFileWindow(): void
    {
        $a = [...self::source('a'), 'audioStreamIndex' => 1];
        $sameFile = [...$a, 'linkId' => 'same-file', 'episodeId' => 'same-file'];
        $other = [...self::source('other'), 'audioStreamIndex' => 1];
        $extractor = $this->createStub(IntroAudioExtractorInterface::class);
        $extractor->method('extract')->willReturn(new AudioFingerprint([], 123.8, 2200, 'test'));
        $detector = new IntroDetector($extractor);
        $state = [];
        for ($turn = 0; $turn < 3; ++$turn) {
            $state = $detector->advance([$a, $sameFile, $other], $state)['state'];
        }

        $keys = array_column($state['windows'], 'key');
        self::assertCount(3, $keys);
        foreach ($keys as $key) {
            self::assertMatchesRegularExpression('/^[0-9a-f]{32}$/D', $key);
        }
        self::assertSame($keys[0], $keys[1]);
        self::assertNotSame($keys[0], $keys[2]);
    }

    public function testAllChapterCohortCompletesWithoutNativeWork(): void
    {
        $source = self::source('episode');
        $source['chapters'] = [['title' => 'Intro', 'start' => 10.0, 'end' => 35.0]];
        $source['audioStreamIndex'] = 0;
        $extractor = $this->createMock(IntroAudioExtractorInterface::class);
        $extractor->expects(self::never())->method('extract');
        $turn = new IntroDetector($extractor)->advance([$source]);
        self::assertTrue($turn['complete']);
        self::assertSame(35_000, $turn['results']['episode']['endMs']);
    }

    public function testUncertainNativeFailurePropagatesInsteadOfPublishingAMiss(): void
    {
        $source = self::source('episode');
        $source['audioStreamIndex'] = 0;
        $extractor = $this->createStub(IntroAudioExtractorInterface::class);
        $extractor->method('extract')->willThrowException(new RuntimeException('Termination unknown.'));
        $this->expectException(RuntimeException::class);
        new IntroDetector($extractor)->advance([$source]);
    }

    public function testRetryRetainsOnlySuccessfulSourceWindows(): void
    {
        $a = self::source('a');
        $b = self::source('b');
        $b['audioStreamIndex'] = 0;
        $extractor = $this->createMock(IntroAudioExtractorInterface::class);
        $extractor->expects(self::once())->method('extract')->with('b')->willReturn(new AudioFingerprint([], 123.8, 2200, 'test'));
        $detector = new IntroDetector($extractor);
        $state = $detector->retryFailures([$a, $b], [
            'version' => IntroDetector::VERSION,
            'failures' => ['b' => 'Decode error.'],
            'windows' => [['source' => 0], ['source' => 1]],
        ]);
        self::assertSame([['source' => 0]], $state['windows']);
        self::assertSame([], $state['failures']);
        self::assertFalse($detector->advance([$a, $b], $state)['complete']);
    }

    /**
     * @param list<array<string,mixed>> $sources
     * @return array<string,mixed>
     */
    private function detect(array $sources, ?IntroAudioExtractorInterface $extractor = null): array
    {
        $extractor ??= $this->createStub(IntroAudioExtractorInterface::class);
        $detector = new IntroDetector($extractor);
        $state = [];
        do {
            $turn = $detector->advance($sources, $state);
            $state = json_decode(json_encode($turn['state'], JSON_THROW_ON_ERROR), true, flags: JSON_THROW_ON_ERROR);
        } while (!$turn['complete']);
        return $turn['results'];
    }

    /** @return array<string,mixed> */
    private static function source(string $id): array
    {
        return ['linkId' => $id, 'episodeId' => $id, 'fileId' => $id, 'fileHash' => $id, 'path' => $id, 'durationMs' => 180_000, 'audioStreamIndex' => null, 'sourceTimestampOrigin' => 0.0, 'chapters' => []];
    }
}
