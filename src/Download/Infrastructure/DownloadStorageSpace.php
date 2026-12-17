<?php

declare(strict_types=1);

namespace App\Download\Infrastructure;

use App\Download\Application\Port\DownloadStorageSpaceInterface;
use Symfony\Component\DependencyInjection\Attribute\AsAlias;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/** Downloads live under the convert storage, which may not hold their directory yet. */
#[AsAlias(DownloadStorageSpaceInterface::class)]
final readonly class DownloadStorageSpace implements DownloadStorageSpaceInterface
{
    public function __construct(
        #[Autowire(env: 'CONVERT_STORAGE_PATH')]
        private string $storagePath,
    ) {
    }

    public function freeBytes(): ?int
    {
        $free = @disk_free_space($this->storagePath);

        return $free === false ? null : (int) $free;
    }
}
