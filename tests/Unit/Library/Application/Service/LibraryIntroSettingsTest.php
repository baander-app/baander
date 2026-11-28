<?php

declare(strict_types=1);

namespace App\Tests\Unit\Library\Application\Service;

use App\Library\Application\Service\LibraryIntroSettings;
use App\Library\Application\Service\LibraryLookup;
use App\Library\Domain\Model\Library;
use App\Library\Domain\Repository\LibraryRepositoryInterface;
use App\Library\Domain\ValueObject\LibraryPath;
use App\Library\Domain\ValueObject\LibrarySlug;
use App\Library\Domain\ValueObject\LibraryType;
use App\Shared\Application\Exception\InvalidInputException;
use App\Shared\Domain\ValueObject\FilesystemType;
use PHPUnit\Framework\TestCase;

final class LibraryIntroSettingsTest extends TestCase
{
    public function testEnablingPersistsOnceAndRepeatingTheValueDoesNotSave(): void
    {
        $library = $this->library(LibraryType::TvShow);
        $repository = $this->createMock(LibraryRepositoryInterface::class);
        $repository->method('findVisibleBySlug')->willReturn($library);
        $repository->expects(self::once())->method('save')->with($library);
        $settings = new LibraryIntroSettings(new LibraryLookup($repository), $repository);

        self::assertFalse($settings->read('television')['enabled']);
        self::assertTrue($settings->update('television', true)['enabled']);
        self::assertTrue($settings->update('television', true)['enabled']);
        self::assertSame($library->getId(), $settings->read('television')['libraryId']);
    }

    public function testSavingUnchangedDisabledStateDoesNotPersist(): void
    {
        $repository = $this->createMock(LibraryRepositoryInterface::class);
        $repository->method('findVisibleBySlug')->willReturn($this->library(LibraryType::TvShow));
        $repository->expects(self::never())->method('save');
        $settings = new LibraryIntroSettings(new LibraryLookup($repository), $repository);

        self::assertFalse($settings->update('television', false)['enabled']);
    }

    public function testNonTvLibrariesRejectIntroSettings(): void
    {
        $repository = $this->createMock(LibraryRepositoryInterface::class);
        $repository->method('findVisibleBySlug')->willReturn($this->library(LibraryType::Music));
        $repository->expects(self::never())->method('save');
        $settings = new LibraryIntroSettings(new LibraryLookup($repository), $repository);
        $this->expectException(InvalidInputException::class);

        $settings->update('television', true);
    }

    private function library(LibraryType $type): Library
    {
        return Library::create('Television', new LibrarySlug('television'), new LibraryPath('/media/tv'), $type, FilesystemType::Local);
    }
}
