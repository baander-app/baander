<?php

declare(strict_types=1);

namespace App\SpokenAudio\Application\Service;

use App\Library\Application\Port\SpokenAudioFoldersInterface;
use App\Library\Domain\ValueObject\LibraryType;
use App\SpokenAudio\Domain\Service\BookGrouping;
use App\SpokenAudio\Domain\Service\ShowFolders;
use Symfony\Component\DependencyInjection\Attribute\AsAlias;

#[AsAlias(SpokenAudioFoldersInterface::class)]
final readonly class SpokenAudioFolders implements SpokenAudioFoldersInterface
{
    #[\Override]
    public function importFolder(string $libraryType, string $folder): string
    {
        return $libraryType === LibraryType::Podcast->value ? ShowFolders::showFolder($folder) : BookGrouping::importFolder($folder);
    }
}
