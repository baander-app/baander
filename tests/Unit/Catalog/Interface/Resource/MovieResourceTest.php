<?php

declare(strict_types=1);

namespace App\Tests\Unit\Catalog\Interface\Resource;

use App\Catalog\Domain\Model\Movie;
use App\Catalog\Interface\Resource\MovieResource;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;
use PHPUnit\Framework\TestCase;

final class MovieResourceTest extends TestCase
{
    public function testMemberProjectionKeepsNamedGenreLinks(): void
    {
        $genres = [['slug' => 'science-fiction', 'name' => 'Science Fiction']];
        $resource = MovieResource::from($this->row() + ['genres' => $genres]);

        self::assertSame($genres, $resource['genres']);
    }

    public function testOlderProjectionWithoutGenresHasAnEmptyGenreList(): void
    {
        self::assertSame([], MovieResource::from($this->row())['genres']);
    }

    public function testAVersionKeepsWhyTheServerCannotPlayIt(): void
    {
        $version = [
            'publicId' => new PublicId()->toString(),
            'width' => 720,
            'height' => 576,
            'duration' => 6_300,
            'videoBitrate' => null,
            'positionSeconds' => null,
            'lastPlayedAt' => null,
            'source' => ['kind' => 'disc', 'format' => 'dvd', 'name' => 'Heat', 'menu' => false, 'playable' => false, 'unavailableReason' => 'disc_title_requires_encoding'],
        ];

        self::assertSame([$version], MovieResource::from(['videos' => [$version]] + $this->row())['videos']);
    }

    /** @return array<string,mixed> */
    private function row(): array
    {
        return [
            'movie' => Movie::create(Uuid::v7(), 'Night Signal'),
            'videos' => [],
            'extras' => [],
            'libraryPublicId' => new PublicId()->toString(),
            'metadataSource' => null,
            'watched' => false,
            'progress' => null,
            'defaultVideoPublicId' => null,
        ];
    }
}
