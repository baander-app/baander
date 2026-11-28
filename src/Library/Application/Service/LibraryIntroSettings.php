<?php

declare(strict_types=1);

namespace App\Library\Application\Service;

use App\Library\Application\Port\LibraryIntroSettingsInterface;
use App\Library\Domain\Model\Library;
use App\Library\Domain\Repository\LibraryRepositoryInterface;
use App\Library\Domain\ValueObject\LibraryType;
use App\Shared\Application\Exception\InvalidInputException;
use App\Shared\Domain\Model\Uuid;
use App\Shared\Domain\ValueObject\LibraryReadScope;

final readonly class LibraryIntroSettings implements LibraryIntroSettingsInterface
{
    public function __construct(
        private LibraryLookup $lookup,
        private LibraryRepositoryInterface $libraries,
    ) {
    }

    /** @return array{libraryId: Uuid, enabled: bool} */
    public function read(string $identifier): array
    {
        return $this->result($this->library($identifier));
    }

    /** @return array{libraryId: Uuid, enabled: bool} */
    public function update(string $identifier, bool $enabled): array
    {
        $library = $this->library($identifier);
        if ($library->isIntroAnalysisEnabled() !== $enabled) {
            $library->setIntroAnalysisEnabled($enabled);
            $this->libraries->save($library);
        }

        return $this->result($library);
    }

    private function library(string $identifier): Library
    {
        $library = $this->lookup->byIdentifier($identifier, LibraryReadScope::unrestricted());
        if ($library->getType() !== LibraryType::TvShow) {
            throw new InvalidInputException('Intro analysis is available only for TV libraries.');
        }

        return $library;
    }

    /** @return array{libraryId: Uuid, enabled: bool} */
    private function result(Library $library): array
    {
        return ['libraryId' => $library->getId(), 'enabled' => $library->isIntroAnalysisEnabled()];
    }
}
