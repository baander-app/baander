<?php

declare(strict_types=1);

namespace App\Tests\Unit\Library\Domain\Event;

use App\Library\Domain\Event\LibraryDiscBackupObserved;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

final class LibraryDiscBackupObservedTest extends TestCase
{
    public function testThePayloadRoundTripsThroughJson(): void
    {
        $event = new LibraryDiscBackupObserved(
            '0199fba0-7c00-7000-8000-000000000002',
            '0199fba0-7c00-7000-8000-000000000001',
            'Heat (1995)/VIDEO_TS',
            'dvd_folder',
            true,
            ['format' => 'dvd', 'titles' => [
                ['key' => 'dvd:title:1', 'number' => 1, 'duration' => 60.0, 'chapters' => [['number' => 1, 'start' => 0.0, 'end' => 60.0]]],
            ]],
            new \DateTimeImmutable('2026-12-01T12:00:00.123456+00:00'),
        );

        $json = json_encode($event->toPayload(), JSON_THROW_ON_ERROR);
        $restored = LibraryDiscBackupObserved::fromPayload(json_decode($json, true, flags: JSON_THROW_ON_ERROR));

        self::assertEquals($event, $restored);
        self::assertSame('library.disc_backup_observed', $restored->eventName());
    }

    public function testEntryPointsAndLinearityRoundTripAndATableWithoutThemStaysWithout(): void
    {
        $title = ['key' => 'dvd:title:1', 'number' => 1, 'duration' => 60.0, 'chapters' => [['number' => 1, 'start' => 0.0, 'end' => 60.0]]];
        $metadata = ['format' => 'dvd', 'titles' => [
            [...$title, 'entryPoints' => [['search' => 0.0, 'start' => 0.1], ['search' => 30.0, 'start' => 31.5]], 'linear' => false],
            [...$title, 'key' => 'dvd:title:2', 'number' => 2],
        ]];
        $decoded = json_decode(json_encode($metadata, JSON_THROW_ON_ERROR), true, flags: JSON_THROW_ON_ERROR);

        self::assertSame($metadata, LibraryDiscBackupObserved::metadataFromPayload($decoded));
    }

    public function testBlurayByteOffsetsAndKeyframeGapsRoundTrip(): void
    {
        $title = ['key' => 'bluray:playlist:00001', 'number' => 1, 'duration' => 12.012, 'chapters' => [['number' => 1, 'start' => 0.0, 'end' => 12.012]]];
        $metadata = ['format' => 'bluray', 'titles' => [
            [...$title, 'entryPoints' => [['offset' => 768, 'start' => 0.0], ['offset' => 7936512, 'start' => 4.000711111]], 'keyframeGap' => 1.006933333],
            [...$title, 'key' => 'bluray:playlist:00002', 'number' => 2, 'entryPoints' => []],
            [...$title, 'key' => 'bluray:playlist:00003', 'number' => 3],
        ]];
        $decoded = json_decode(json_encode($metadata, JSON_THROW_ON_ERROR), true, flags: JSON_THROW_ON_ERROR);

        self::assertSame($metadata, LibraryDiscBackupObserved::metadataFromPayload($decoded));

        $decoded['titles'][0]['entryPoints'][1]['offset'] = 7936512.5;
        $this->expectException(InvalidArgumentException::class);
        LibraryDiscBackupObserved::metadataFromPayload($decoded);
    }

    public function testAnAbsentBackupCarriesNoMetadata(): void
    {
        $event = new LibraryDiscBackupObserved('0199fba0-7c00-7000-8000-000000000002', '0199fba0-7c00-7000-8000-000000000001', 'Heat.iso', 'iso_image', false, null);

        self::assertNull(LibraryDiscBackupObserved::fromPayload($event->toPayload())->metadata);
    }

    public function testAMalformedTitleTableIsRefused(): void
    {
        $payload = new LibraryDiscBackupObserved('0199fba0-7c00-7000-8000-000000000002', '0199fba0-7c00-7000-8000-000000000001', 'Heat.iso', 'iso_image', true, null)->toPayload();
        $payload['metadata'] = ['format' => 'hddvd', 'titles' => []];

        $this->expectException(InvalidArgumentException::class);
        LibraryDiscBackupObserved::fromPayload($payload);
    }
}
