<?php

declare(strict_types=1);

namespace App\Tests\Unit\Catalog\Application\Service;

use App\Catalog\Application\Service\MovieDiscIngest;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class MovieDiscIngestFeatureTest extends TestCase
{
    /** @return iterable<string, array{list<array{number: int, duration: float, linear?: bool}>, ?string}> */
    public static function titleTables(): iterable
    {
        yield 'the longest title' => [[['number' => 1, 'duration' => 600.0], ['number' => 2, 'duration' => 6000.0]], 'dvd:title:2'];
        yield 'the lowest number among equals' => [[['number' => 3, 'duration' => 6000.0], ['number' => 2, 'duration' => 6000.0]], 'dvd:title:2'];
        yield 'the longest linear title over a longer gallery' => [
            [['number' => 3, 'duration' => 980.0, 'linear' => true], ['number' => 5, 'duration' => 1190.0, 'linear' => false], ['number' => 9, 'duration' => 550.0, 'linear' => true]],
            'dvd:title:3',
        ];
        yield 'a table read before linearity counts every title' => [
            [['number' => 3, 'duration' => 980.0], ['number' => 5, 'duration' => 1190.0]],
            'dvd:title:5',
        ];
        yield 'the longest title when none is linear' => [
            [['number' => 1, 'duration' => 60.0, 'linear' => false], ['number' => 2, 'duration' => 90.0, 'linear' => false]],
            'dvd:title:2',
        ];
        yield 'no title' => [[], null];
    }

    /** @param list<array{number: int, duration: float, linear?: bool}> $titles */
    #[DataProvider('titleTables')]
    public function testTheFeatureIsTheLongestLinearTitle(array $titles, ?string $feature): void
    {
        $table = array_map(
            static fn (array $title): array => ['key' => 'dvd:title:' . $title['number'], 'chapters' => [], ...$title],
            $titles,
        );

        self::assertSame($feature, MovieDiscIngest::featureKey($table));
    }
}
