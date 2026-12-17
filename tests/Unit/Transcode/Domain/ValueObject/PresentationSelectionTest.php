<?php

declare(strict_types=1);

namespace App\Tests\Unit\Transcode\Domain\ValueObject;

use App\Shared\Domain\Model\Uuid;
use App\Transcode\Domain\Model\TranscodeJob;
use App\Transcode\Domain\ValueObject\PresentationSelection;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class PresentationSelectionTest extends TestCase
{
    public function testIdentityIncludesSourceStreamsContainerAndEncodingConfiguration(): void
    {
        $copy = new PresentationSelection('copy', 'source-hash', 2, 4, 'mp4');
        self::assertMatchesRegularExpression('/\A[a-f0-9]{32}\z/D', $copy->canonicalKey());
        self::assertSame(
            $copy->canonicalKey(),
            PresentationSelection::fromArray($copy->jsonSerialize())->canonicalKey(),
        );
        foreach ([
            new PresentationSelection('copy', 'different-source', 2, 4, 'mp4'),
            new PresentationSelection('copy', 'source-hash', 3, 4, 'mp4'),
            new PresentationSelection('copy', 'source-hash', 2, null, 'mp4'),
            new PresentationSelection('copy', 'source-hash', 2, 4, 'webm'),
            new PresentationSelection('encode', 'source-hash', 2, 4, 'mp4', 'config-one'),
            new PresentationSelection('encode', 'source-hash', 2, 4, 'mp4', 'config-two'),
        ] as $selection) {
            self::assertNotSame($copy->canonicalKey(), $selection->canonicalKey());
        }
        self::assertNotSame(
            (new PresentationSelection('encode', 'source-hash', 2, 4, 'mp4', 'config-one'))->canonicalKey(),
            (new PresentationSelection('encode', 'source-hash', 2, 4, 'mp4', 'config-two'))->canonicalKey(),
        );
    }

    public function testAudioCorrectionRoundTripsAndChangesPresentationIdentity(): void
    {
        $base = new PresentationSelection('encode', 'hash', 0, 2, 'mp4', 'configuration');
        foreach ([-10000, -750, 750, 10000] as $offset) {
            $selection = new PresentationSelection('encode', 'hash', 0, 2, 'mp4', 'configuration', $offset);
            self::assertSame($offset, PresentationSelection::fromArray($selection->jsonSerialize())->audioOffsetMs);
            self::assertNotSame($base->canonicalKey(), $selection->canonicalKey());
        }
        $this->expectException(\InvalidArgumentException::class);
        PresentationSelection::fromArray([...$base->jsonSerialize(), 'audioOffsetMs' => 0.5]);
    }

    /**
     * A copy that keeps its source audio for a passthrough destination is a presentation of its own,
     * while a copy that converts keeps the identity it has always had.
     */
    public function testKeepingTheSourceAudioRoundTripsAndChangesOnlyThatCopysIdentity(): void
    {
        $converted = new PresentationSelection('copy', 'source-hash', 0, 1, 'mp4');
        $kept = new PresentationSelection('copy', 'source-hash', 0, 1, 'mp4', audioPassthrough: true);

        self::assertNotSame($converted->canonicalKey(), $kept->canonicalKey());
        self::assertTrue(PresentationSelection::fromArray($kept->jsonSerialize())->audioPassthrough);
        self::assertSame($kept->canonicalKey(), PresentationSelection::fromArray($kept->jsonSerialize())->canonicalKey());
        self::assertSame([
            'mode' => 'copy', 'sourceHash' => 'source-hash', 'videoStreamIndex' => 0, 'audioStreamIndex' => 1, 'outputContainer' => 'mp4',
            'encodingFingerprint' => null, 'audioOffsetMs' => 0, 'selectedSubtitleKey' => null, 'subtitleRevision' => null, 'subtitleOffsetMs' => 0,
        ], $converted->jsonSerialize(), 'A copy that converts serializes, and so keys, as before.');
    }

    /** Only a copy with audio keeps its source audio: an encode always encodes it. */
    public function testOnlyACopyWithAudioKeepsItsSourceAudio(): void
    {
        foreach ([
            static fn(): PresentationSelection => new PresentationSelection('encode', 'source-hash', 0, 1, 'mp4', 'configuration', audioPassthrough: true),
            static fn(): PresentationSelection => new PresentationSelection('copy', 'source-hash', 0, null, 'mp4', audioPassthrough: true),
        ] as $invalid) {
            try {
                $invalid();
                self::fail('The selection was accepted.');
            } catch (\InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function testCopyJobRetainsSourceDimensionsWithoutAQualityTier(): void
    {
        $selection = new PresentationSelection('copy', 'source-hash', 2, null, 'mp4');
        $job = TranscodeJob::createCopy(Uuid::generate(), '/cache', Uuid::generate(), $selection, 1920, 1080);
        self::assertSame('copy', $job->getQualityTierName());
        self::assertSame($selection, $job->getPresentationSelection());
        self::assertSame(1920, $job->getWidth());
        self::assertSame(1080, $job->getHeight());
    }

    #[DataProvider('invalidSelections')]
    public function testInvalidSelectionsAreRejected(
        string $mode,
        string $hash,
        ?int $video,
        ?int $audio,
        string $container,
        ?string $configuration,
    ): void {
        $this->expectException(\InvalidArgumentException::class);
        new PresentationSelection($mode, $hash, $video, $audio, $container, $configuration);
    }

    /** @return list<array{string, string, ?int, ?int, string, ?string}> */
    public static function invalidSelections(): array
    {
        return [
            ['invalid', 'hash', 0, null, 'mp4', null],
            ['copy', '', 0, null, 'mp4', null],
            ['copy', 'hash', -1, null, 'mp4', null],
            ['copy', 'hash', null, null, 'mp4', null],
            ['copy', 'hash', 0, null, '', null],
            ['encode', 'hash', 0, null, 'mp4', null],
            ['copy', 'hash', 0, null, 'mp4', 'configuration'],
        ];
    }
}
