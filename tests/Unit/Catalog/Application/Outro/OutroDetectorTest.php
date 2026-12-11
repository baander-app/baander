<?php

declare(strict_types=1);

namespace App\Tests\Unit\Catalog\Application\Outro;

use App\Catalog\Application\Intro\AudioFingerprint;
use App\Catalog\Application\Intro\IntroAudioExtractorInterface;
use App\Catalog\Application\Intro\IntroAudioExtractionException;
use App\Catalog\Application\Outro\OutroVisualExtractionException;
use App\Catalog\Application\Outro\OutroDetector;
use App\Catalog\Application\Outro\OutroVisualEvidenceInterface;
use App\Catalog\Application\Intro\FingerprintMatcher;
use PHPUnit\Framework\TestCase;

final class OutroDetectorTest extends TestCase
{
    public function testFirstCreditChapterWinsBeforeClosingSceneAndFinalCredits(): void
    {
        $extractor = $this->createMock(IntroAudioExtractorInterface::class);
        $extractor->expects(self::never())->method('extract');
        $source = self::source('one');
        $source['chapters'] = [
            ['title' => 'End Credits', 'start' => 220.0, 'end' => 240.0],
            ['title' => 'Post credits scene', 'start' => 240.0, 'end' => 270.0],
            ['title' => 'End Credits', 'start' => 270.0, 'end' => 300.0],
        ];
        self::assertSame(['one' => ['source' => 'chapter', 'startMs' => 220_000]], self::detect(new OutroDetector($extractor), [$source]));
    }

    public function testGenericCreditChapterCannotProveEndCredits(): void
    {
        $source = self::source('one');
        $source['chapters'] = [
            ['title' => 'Credits', 'start' => 10.0, 'end' => 30.0],
            ['title' => 'Opening Credits', 'start' => 40.0, 'end' => 60.0],
        ];
        $extractor = $this->createMock(IntroAudioExtractorInterface::class);
        $extractor->expects(self::never())->method('extract');
        self::assertSame(['one' => null], self::detect(new OutroDetector($extractor), [$source]));
    }

    public function testUnattributedSharedFileAndThemeOnlyRemainUnknown(): void
    {
        $extractor = $this->createMock(IntroAudioExtractorInterface::class);
        $extractor->expects(self::never())->method('extract');
        $shared = self::source('shared');
        $shared['ownershipRequired'] = true;
        $shared['chapters'] = [['title' => 'End Credits', 'start' => 220.0, 'end' => 300.0]];
        self::assertSame(['shared' => null, 'theme' => null], self::detect(new OutroDetector($extractor), [$shared, self::source('theme')]));
    }

    public function testSharedFileCreditBelongsOnlyToItsResolvedEpisode(): void
    {
        $source = self::source('one');
        $source['ownershipRequired'] = true;
        $source['ownershipRanges'] = [
            ['episodeId' => 'one', 'startMs' => 0, 'endMs' => 150_000],
            ['episodeId' => 'two', 'startMs' => 150_000, 'endMs' => 300_000],
        ];
        $source['chapters'] = [
            ['title' => 'End Credits', 'start' => 125.0, 'end' => 150.0],
            ['title' => 'End Credits', 'start' => 270.0, 'end' => 300.0],
        ];
        $other = [...$source, 'linkId' => 'two', 'episodeId' => 'two'];
        $extractor = $this->createStub(IntroAudioExtractorInterface::class);
        self::assertSame([
            'one' => ['source' => 'chapter', 'startMs' => 125_000],
            'two' => ['source' => 'chapter', 'startMs' => 270_000],
        ], self::detect(new OutroDetector($extractor), [$source, $other]));
    }

    public function testTwoIndependentCreditReferencesLocateChapterlessCandidate(): void
    {
        $words = array_map(static fn (int $index): int => crc32('theme:' . $index), range(0, 239));
        $audio = [];
        $sources = [];
        foreach (['target', 'reference-a', 'reference-b'] as $index => $id) {
            $source = self::source($id);
            $source['durationMs'] = 180_000;
            $source['audioStreamIndex'] = 0;
            if ($index > 0) {
                $source['chapters'] = [['title' => 'End Credits', 'start' => 120.0, 'end' => 150.0]];
            }
            $noise = array_map(static fn (int $word): int => crc32($id . ':' . $word), range(0, 1399));
            array_splice($noise, 960, count($words), $words);
            $audio[$id] = $noise;
            $sources[] = $source;
        }
        $extractor = $this->createStub(IntroAudioExtractorInterface::class);
        $extractor->method('extract')->willReturnCallback(static fn (string $path): AudioFingerprint => new AudioFingerprint($audio[$path], 125.0, 0.0, 'test'));
        $visual = $this->createStub(OutroVisualEvidenceInterface::class);
        $visual->method('frames')->willReturnCallback(static fn (string $path, int $start): array => $path !== 'target' ? [CreditCardOnsetTest::frame($start, [85])] : [
            CreditCardOnsetTest::frame(119_500, []), CreditCardOnsetTest::frame(120_000, [85]),
            CreditCardOnsetTest::frame(120_500, [85]), CreditCardOnsetTest::frame(121_000, [85]), CreditCardOnsetTest::frame(121_500, [85]),
        ]);
        $result = self::detect(new OutroDetector($extractor, new FingerprintMatcher(), $visual), $sources);
        self::assertSame(['source' => 'fingerprint', 'startMs' => 120_000], $result['target']);
        $sources = array_map(static fn (array $source): array => [...$source, 'chapters' => []], $sources);
        $unreferencedVisual = $this->createStub(OutroVisualEvidenceInterface::class);
        $unreferencedVisual->method('frames')->willReturn([
            CreditCardOnsetTest::frame(119_500, []), CreditCardOnsetTest::frame(120_000, [60, 90]),
            CreditCardOnsetTest::frame(120_500, [60, 90]), CreditCardOnsetTest::frame(121_000, [60, 90]), CreditCardOnsetTest::frame(121_500, [60, 90]),
        ]);
        $unreferenced = self::detect(new OutroDetector($extractor, new FingerprintMatcher(), $unreferencedVisual), $sources, true);
        self::assertSame(['source' => 'fingerprint', 'startMs' => 120_000], $unreferenced['target']);
        self::assertSame(['target' => null, 'reference-a' => null, 'reference-b' => null], self::detect(new OutroDetector($extractor), $sources));
    }

    public function testCompetingVisualCreditSequencesRemainUnknownAcrossResumedTasks(): void
    {
        foreach ([[10_000, 87_000, null], [87_000, 87_250, 87_000]] as [$first, $second, $expected]) {
            $source = self::source('episode');
            $points = [$first, $second];
            $visual = $this->createMock(OutroVisualEvidenceInterface::class);
            $visual->expects(self::exactly(2))->method('frames')->willReturnCallback(static function () use (&$points): array {
                $point = array_shift($points);

                return [CreditCardOnsetTest::frame($point - 500, []),
                    CreditCardOnsetTest::frame($point, [60, 90]),
                    CreditCardOnsetTest::frame($point + 500, [60, 90]),
                    CreditCardOnsetTest::frame($point + 1500, [60, 90])];
            });
            $state = ['version' => OutroDetector::VERSION, 'windows' => [], 'failures' => [],
                'chapters' => ['episode' => null], 'visualResults' => ['episode' => null], 'visualCursor' => 0,
                'visualTasks' => array_map(static fn (int $time): array => [
                    'source' => 0, 'startMs' => $time, 'reference' => false, 'referenceSource' => null,
                ], [$first, $second])];
            $detector = new OutroDetector($this->createStub(IntroAudioExtractorInterface::class), new FingerprintMatcher(), $visual);
            for ($turn = 0; $turn < 3; ++$turn) {
                $result = $detector->advance([$source], $state);
                $state = $result['state'];
            }
            self::assertTrue($result['complete']);
            $actual = $result['results']['episode']['startMs'] ?? null;
            self::assertSame($expected, $actual);
        }
    }

    public function testPermanentAudioFailureDiscardsPartialWindowsAndPreservesOtherEpisodes(): void
    {
        $bad = self::source('bad');
        $bad['audioStreamIndex'] = 0;
        $good = self::source('good');
        $good['chapters'] = [['title' => 'End Credits', 'start' => 250.0, 'end' => 300.0]];
        $extractor = $this->createMock(IntroAudioExtractorInterface::class);
        $calls = 0;
        $extractor->expects(self::exactly(2))->method('extract')->willReturnCallback(static function () use (&$calls): AudioFingerprint {
            if (++$calls === 2) {
                throw new IntroAudioExtractionException('Invalid data found when processing input', sourceFailure: true);
            }

            return new AudioFingerprint([1, 2, 3], 125.0, 0.0, 'test');
        });
        $detector = new OutroDetector($extractor);
        $first = $detector->advance([$bad, $good]);
        self::assertCount(1, $first['state']['windows']);
        $failed = $detector->advance([$bad, $good], $first['state']);
        self::assertSame([], $failed['state']['windows']);
        self::assertArrayHasKey('bad', $failed['state']['failures']);
        $complete = $detector->advance([$bad, $good], $failed['state']);
        self::assertTrue($complete['complete']);
        self::assertSame(['bad' => null, 'good' => ['source' => 'chapter', 'startMs' => 250_000]], $complete['results']);
    }

    public function testLinksToOneFileShareTheWindowThatItsKeyNames(): void
    {
        $a = [...self::source('a'), 'durationMs' => 180_000, 'audioStreamIndex' => 0];
        $sameFile = [...$a, 'linkId' => 'same-file', 'episodeId' => 'same-file'];
        $other = [...self::source('other'), 'durationMs' => 180_000, 'audioStreamIndex' => 0];
        $extractor = $this->createMock(IntroAudioExtractorInterface::class);
        $extractor->expects(self::exactly(2))->method('extract')->willReturn(new AudioFingerprint([1, 2, 3], 125.0, 0.0, 'test'));
        $detector = new OutroDetector($extractor);
        $state = [];
        for ($turn = 0; $turn < 3; ++$turn) {
            $state = $detector->advance([$a, $sameFile, $other], $state)['state'];
        }

        self::assertSame([[0, 1], [2]], array_column($state['windows'], 'sources'));
        foreach ($state['windows'] as $window) {
            self::assertMatchesRegularExpression('/^[0-9a-f]{32}$/D', $window['key']);
        }
        self::assertNotSame($state['windows'][0]['key'], $state['windows'][1]['key']);
    }

    public function testTransientAudioFailureStillPropagatesForRetry(): void
    {
        $source = self::source('temporary');
        $source['audioStreamIndex'] = 0;
        $extractor = $this->createStub(IntroAudioExtractorInterface::class);
        $extractor->method('extract')->willThrowException(new IntroAudioExtractionException('Worker unavailable.'));
        $this->expectExceptionMessage('Worker unavailable.');
        new OutroDetector($extractor)->advance([$source, self::source('peer')]);
    }

    public function testPermanentVisualFailureSkipsAllLinksOfOnlyThatFile(): void
    {
        $bad = self::source('bad');
        $duplicate = [...$bad, 'linkId' => 'bad-copy'];
        $good = self::source('good');
        $visual = $this->createMock(OutroVisualEvidenceInterface::class);
        $visual->expects(self::exactly(2))->method('frames')->willReturnCallback(static function (string $path): array {
            if ($path === 'bad') {
                throw new OutroVisualExtractionException('Invalid data found when processing input', sourceFailure: true);
            }

            return [CreditCardOnsetTest::frame(120_000, []), CreditCardOnsetTest::frame(120_500, [60, 90]), CreditCardOnsetTest::frame(122_000, [60, 90])];
        });
        $state = ['version' => OutroDetector::VERSION, 'windows' => [], 'failures' => [],
            'chapters' => ['bad' => null, 'good' => null, 'bad-copy' => null],
            'visualResults' => ['bad' => null, 'good' => null, 'bad-copy' => null], 'visualCursor' => 0,
            'visualTasks' => array_map(static fn (int $index): array => ['source' => $index, 'startMs' => 120_000, 'reference' => false, 'referenceSource' => null], [0, 1, 2])];
        $detector = new OutroDetector($this->createStub(IntroAudioExtractorInterface::class), new FingerprintMatcher(), $visual);
        for ($turn = 0; $turn < 4; ++$turn) {
            $result = $detector->advance([$bad, $good, $duplicate], $state);
            $state = $result['state'];
        }
        self::assertTrue($result['complete']);
        self::assertSame(['bad' => null, 'good' => ['source' => 'fingerprint', 'startMs' => 120_500], 'bad-copy' => null], $result['results']);
        self::assertArrayHasKey('bad-copy', $state['failures']);
    }

    /** @return array<string,mixed> */
    private static function source(string $id): array
    {
        return ['linkId' => $id, 'episodeId' => $id, 'fileId' => $id, 'fileHash' => $id, 'path' => $id,
            'durationMs' => 300_000, 'audioStreamIndex' => null, 'sourceTimestampOrigin' => 0.0, 'chapters' => []];
    }

    /** @param list<array<string,mixed>> $sources
     * @return array<string,array{source:string,startMs:int}|null>
     */
    private static function detect(OutroDetector $detector, array $sources, bool $persistWindows = false): array
    {
        $state = [];
        $windows = [];
        for ($turn = 0; $turn < 1000; ++$turn) {
            $result = $detector->advance($sources, $state, null, static fn (array $window): array => $windows[$window['key']]);
            if ($result['complete']) {
                return $result['results'];
            }
            $state = $result['state'];
            if ($persistWindows) {
                foreach ($state['windows'] ?? [] as $index => $window) {
                    if (isset($window['words'])) {
                        $windows[$window['key']] = $window['words'];
                        unset($state['windows'][$index]['words']);
                    }
                }
            }
        }
        self::fail('Outro detector did not finish within bounded turns.');
    }
}
