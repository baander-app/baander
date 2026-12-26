<?php

declare(strict_types=1);

namespace App\Tests\Unit\Catalog\Domain\Service;

use App\Catalog\Domain\Model\Album;
use App\Catalog\Domain\Repository\AlbumRepositoryInterface;
use App\Catalog\Domain\Service\AlbumDuplicateDetector;
use App\Catalog\Domain\Service\TitleNormalizer;
use App\Catalog\Domain\ValueObject\DuplicateGroup;
use App\Shared\Domain\Model\Uuid;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class AlbumDuplicateDetectorTest extends TestCase
{
    private TitleNormalizer $titleNormalizer;

    protected function setUp(): void
    {
        $this->titleNormalizer = new TitleNormalizer();
    }

    public function testTitleNormalizerRemovesDiacritics(): void
    {
        $result = $this->titleNormalizer->normalize('Café Noir');
        $this->assertSame('cafe noir', $result);
    }

    public function testTitleNormalizerRemovesPunctuation(): void
    {
        $result = $this->titleNormalizer->normalize('Hello, World!');
        $this->assertSame('hello world', $result);
    }

    public function testTitleNormalizerRemovesDisambiguationSuffix(): void
    {
        $result = $this->titleNormalizer->normalize('Album [Reprise Records,9362-49433-2,EU]');
        $this->assertSame('album', $result);
    }

    public function testTitleNormalizerRemovesExtraWhitespace(): void
    {
        $result = $this->titleNormalizer->normalize('  Hello    World  ');
        $this->assertSame('hello world', $result);
    }

    public function testDuplicateGroupRequiresAtLeastTwoAlbums(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Duplicate group must contain at least 2 albums.');

        new DuplicateGroup([Uuid::v7()], 0.9);
    }

    public function testDuplicateGroupCanBeCreated(): void
    {
        $id1 = Uuid::v7();
        $id2 = Uuid::v7();

        $group = new DuplicateGroup([$id1, $id2], 0.85);

        $this->assertSame([$id1, $id2], $group->getAlbumIds());
        $this->assertSame(0.85, $group->getConfidence());
        $this->assertSame(2, $group->getAlbumCount());
    }

    /** @return iterable<string, array{list<array{string, list<string>, int|null}>, list<list<int>>}> albums as title, artists and year; groups as positions */
    public static function libraries(): iterable
    {
        yield 'the same title by another artist' => [[['Greatest Hits', ['Ada'], 1990], ['Greatest Hits', ['Ben'], 1990]], []];
        yield 'albums without artists' => [[['Untitled', [], null], ['Untitled', [], null]], []];
        yield 'another year' => [[['Blue', ['Ada'], 1990], ['Blue', ['Ada'], 1991], ['Blue', ['ada'], null]], [[0, 2]]];
        yield 'half of the artists shared' => [[['Duets', ['Ada', 'Ben'], null], ['Duets', ['Ada'], null], ['Duets', ['Ada', 'Cleo', 'Dan'], null]], [[0, 1]]];
        yield 'a similar title, in the order of the library whichever artist is shared' => [
            [['Night Train', ['Ada', 'Ben'], null], ['Morning', ['Ada'], null], ['Night Trains', ['Ben'], null], ['Night Train!', ['Ada'], null], ['Morning', ['Ada'], null]],
            [[0, 2, 3], [1, 4]],
        ];
    }

    /**
     * @param list<array{string, list<string>, int|null}> $albums
     * @param list<list<int>> $expected
     */
    #[DataProvider('libraries')]
    public function testAlbumsThatShareAnArtistATitleAndAYearFormAGroup(array $albums, array $expected): void
    {
        $library = Uuid::v7();
        $stored = [];
        $artists = [];
        foreach ($albums as [$title, $names, $year]) {
            $album = Album::create($library, $title, 'Studio', year: $year);
            $stored[] = $album;
            $artists[$album->getId()->toString()] = array_map(static fn (string $name): array => ['name' => $name, 'role' => null], $names);
        }
        $repository = $this->createStub(AlbumRepositoryInterface::class);
        $repository->method('findByLibrary')->willReturn($stored);
        $repository->method('getArtistNamesForAlbums')->willReturn($artists);

        $groups = (new AlbumDuplicateDetector($repository, $this->titleNormalizer))->findDuplicates($library);

        $positions = array_flip(array_map(static fn (Album $album): string => $album->getId()->toString(), $stored));
        self::assertSame($expected, array_map(
            static fn (DuplicateGroup $group): array => array_map(static fn (Uuid $id): int => $positions[$id->toString()], $group->getAlbumIds()),
            $groups,
        ));
    }
}
