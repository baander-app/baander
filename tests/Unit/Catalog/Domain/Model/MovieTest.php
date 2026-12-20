<?php

declare(strict_types=1);

namespace App\Tests\Unit\Catalog\Domain\Model;

use App\Catalog\Domain\Model\Movie;
use App\Shared\Domain\Model\Uuid;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

final class MovieTest extends TestCase
{
    public function testKnownReleaseDateSurvivesReconstitutionAndPartialMetadata(): void
    {
        $movie = Movie::create(Uuid::v7(), 'Night Signal', 2025);
        $movie->updateMetadata(releaseDate: '2025-08-17');
        $restored = Movie::reconstitute(clone $movie->getState());
        $restored->updateMetadata(overview: 'A new synopsis');

        self::assertSame('2025-08-17', $restored->getReleaseDate());
    }

    public function testAdminEditsLockEverySuppliedField(): void
    {
        $movie = Movie::create(Uuid::v7(), 'Original', 1995, 'Original summary');

        $movie->edit(title: 'Edited', year: 1996, summary: 'Edited summary');

        self::assertSame('Edited', $movie->getTitle());
        self::assertSame(1996, $movie->getYear());
        self::assertSame('Edited summary', $movie->getSummary());
        self::assertSame(['title', 'year', 'summary'], $movie->getLockedFields());
    }

    public function testLaterAdminEditsCanChangeAnAlreadyLockedField(): void
    {
        $movie = Movie::create(Uuid::v7(), 'Original');
        $movie->edit(title: 'First edit');

        $movie->edit(title: 'Second edit');

        self::assertSame('Second edit', $movie->getTitle());
        self::assertSame(['title'], $movie->getLockedFields());
    }

    public function testAutomaticMetadataKeepsAdminFieldsAndAppliesTheOtherFields(): void
    {
        $movie = Movie::create(Uuid::v7(), 'Original', 1995);
        $movie->edit(title: 'Edited title', summary: 'Edited summary');

        $movie->updateMetadata(title: 'Provider title', year: 1996, summary: 'Provider summary', overview: 'Provider overview');

        self::assertSame('Edited title', $movie->getTitle());
        self::assertSame('Edited summary', $movie->getSummary());
        self::assertSame(1996, $movie->getYear());
        self::assertSame('Provider overview', $movie->getOverview());
    }

    public function testAnInvalidAdminTitleChangesNeitherValuesNorLocks(): void
    {
        $movie = Movie::create(Uuid::v7(), 'Original', 1995);
        try {
            $movie->edit(title: ' ', year: 2000);
            self::fail('An empty movie title must fail.');
        } catch (InvalidArgumentException) {
            self::assertSame('Original', $movie->getTitle());
            self::assertSame(1995, $movie->getYear());
            self::assertSame([], $movie->getLockedFields());
        }
    }

    public function testReconstitutionKeepsFieldLocks(): void
    {
        $movie = Movie::create(Uuid::v7(), 'Original', 1995);
        $movie->edit(year: 1996);
        $restored = Movie::reconstitute(clone $movie->getState());

        $restored->updateMetadata(year: 2000);

        self::assertSame(1996, $restored->getYear());
        self::assertSame(['year'], $restored->getLockedFields());
    }

    public function testAdminCanEditEveryMetadataFieldAndClearNullableOnes(): void
    {
        $movie = Movie::create(Uuid::v7(), 'Original', 1995, 'Original summary');
        $movie->updateMetadata(overview: 'Old overview', tagline: 'Old tagline', runtime: 100, rating: 7.0, originalLanguage: 'en', releaseDate: '1995-01-01');

        $movie->edit(
            title: 'Edited',
            year: 1996,
            summary: 'Edited summary',
            overview: 'Edited overview',
            tagline: 'Edited tagline',
            runtime: 120,
            rating: 8.5,
            originalLanguage: 'da',
            releaseDate: '1996-02-03',
        );

        self::assertSame('Edited', $movie->getTitle());
        self::assertSame(1996, $movie->getYear());
        self::assertSame('Edited summary', $movie->getSummary());
        self::assertSame('Edited overview', $movie->getOverview());
        self::assertSame('Edited tagline', $movie->getTagline());
        self::assertSame(120, $movie->getRuntime());
        self::assertSame(8.5, $movie->getRating());
        self::assertSame('da', $movie->getOriginalLanguage());
        self::assertSame('1996-02-03', $movie->getReleaseDate());
        self::assertSame(['title', 'year', 'summary', 'overview', 'tagline', 'runtime', 'rating', 'originalLanguage', 'releaseDate'], $movie->getLockedFields());

        $movie->edit(clearFields: ['year', 'summary', 'overview', 'tagline', 'runtime', 'rating', 'originalLanguage', 'releaseDate']);

        self::assertNull($movie->getYear());
        self::assertNull($movie->getSummary());
        self::assertNull($movie->getOverview());
        self::assertNull($movie->getTagline());
        self::assertNull($movie->getRuntime());
        self::assertNull($movie->getRating());
        self::assertNull($movie->getOriginalLanguage());
        self::assertNull($movie->getReleaseDate());
    }

    public function testAnInvalidRatingOrReleaseDateChangesNothing(): void
    {
        $movie = Movie::create(Uuid::v7(), 'Original', 1995);

        $invalid = [
            static function (Movie $movie): void { $movie->edit(title: 'Changed', rating: 11.0); },
            static function (Movie $movie): void { $movie->edit(title: 'Changed', releaseDate: '2024-02-31'); },
        ];
        foreach ($invalid as $edit) {
            try {
                $edit($movie);
                self::fail('Invalid metadata must fail.');
            } catch (InvalidArgumentException) {
                self::assertSame('Original', $movie->getTitle());
                self::assertSame(1995, $movie->getYear());
                self::assertSame([], $movie->getLockedFields());
            }
        }
    }

    public function testProviderMetadataKeepsLockedFieldsAndFillsTheRest(): void
    {
        $movie = Movie::create(Uuid::v7(), 'Original');
        $movie->edit(title: 'Manual title', overview: 'Manual overview');
        $movie->setPosterUrl('/api/images/poster/file');
        $movie->lockField('posterUrl');

        $movie->updateMetadata(
            title: 'Provider title',
            overview: 'Provider overview',
            tagline: 'Provider tagline',
            posterUrl: 'https://provider.example/poster.jpg',
            backdropUrl: 'https://provider.example/backdrop.jpg',
            runtime: 90,
            rating: 7.5,
            originalLanguage: 'en',
            releaseDate: '2001-05-04',
        );

        self::assertSame('Manual title', $movie->getTitle());
        self::assertSame('Manual overview', $movie->getOverview());
        self::assertSame('/api/images/poster/file', $movie->getPosterUrl());
        self::assertSame('https://provider.example/backdrop.jpg', $movie->getBackdropUrl());
        self::assertSame('Provider tagline', $movie->getTagline());
        self::assertSame(90, $movie->getRuntime());
        self::assertSame(7.5, $movie->getRating());
        self::assertSame('en', $movie->getOriginalLanguage());
        self::assertSame('2001-05-04', $movie->getReleaseDate());
    }
}
