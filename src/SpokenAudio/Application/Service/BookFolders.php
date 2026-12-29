<?php

declare(strict_types=1);

namespace App\SpokenAudio\Application\Service;

use App\Library\Application\Port\SpokenAudioFoldersInterface;
use App\SpokenAudio\Domain\Service\BookGrouping;
use Symfony\Component\DependencyInjection\Attribute\AsAlias;

#[AsAlias(SpokenAudioFoldersInterface::class)]
final readonly class BookFolders implements SpokenAudioFoldersInterface
{
    #[\Override]
    public function importFolder(string $folder): string
    {
        return BookGrouping::importFolder($folder);
    }
}
