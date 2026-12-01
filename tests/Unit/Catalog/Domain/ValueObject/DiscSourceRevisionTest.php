<?php

declare(strict_types=1);

namespace App\Tests\Unit\Catalog\Domain\ValueObject;

use App\Catalog\Domain\ValueObject\DiscSourceRevision;
use PHPUnit\Framework\TestCase;

final class DiscSourceRevisionTest extends TestCase
{
    public function testTheRevisionSurvivesJsonNumberAndTitleOrderDifferences(): void
    {
        $read = ['format' => 'dvd', 'titles' => [
            ['key' => 'dvd:title:1', 'number' => 1, 'duration' => 60.0, 'chapters' => [['number' => 1, 'start' => 0.0, 'end' => 60.0]]],
            ['key' => 'dvd:title:2', 'number' => 2, 'duration' => 12.25, 'chapters' => []],
        ]];
        $stored = ['titles' => [
            ['number' => 2, 'key' => 'dvd:title:2', 'chapters' => [], 'duration' => 12.25],
            ['duration' => 60, 'number' => 1, 'key' => 'dvd:title:1', 'chapters' => [['end' => 60, 'start' => 0, 'number' => 1]]],
        ], 'format' => 'dvd'];

        self::assertMatchesRegularExpression('/^[0-9a-f]{64}$/D', DiscSourceRevision::of($read));
        self::assertSame(DiscSourceRevision::of($read), DiscSourceRevision::of($stored));
    }

    public function testAChangedTitleTableChangesTheRevision(): void
    {
        $metadata = ['format' => 'bluray', 'titles' => [
            ['key' => 'bluray:playlist:00800', 'number' => 800, 'duration' => 5400.0, 'chapters' => [['number' => 1, 'start' => 0.0, 'end' => 5400.0]]],
        ]];
        $chapter = $metadata;
        $chapter['titles'][0]['chapters'][0]['start'] = 0.5;
        $format = $metadata;
        $format['format'] = 'dvd';

        self::assertNotSame(DiscSourceRevision::of($metadata), DiscSourceRevision::of($chapter));
        self::assertNotSame(DiscSourceRevision::of($metadata), DiscSourceRevision::of($format));
    }
}
