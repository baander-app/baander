<?php

declare(strict_types=1);

namespace App\Download\Infrastructure;

use App\Download\Application\Port\DownloadSourcePinsInterface;
use App\Download\Domain\Model\SourcePin;
use Symfony\Component\DependencyInjection\Attribute\AsAlias;

#[AsAlias(DownloadSourcePinsInterface::class)]
final readonly class DownloadSourcePins implements DownloadSourcePinsInterface
{
    public function pin(string $contentHash, string $path): ?SourcePin
    {
        clearstatcache(true, $path);
        $size = @filesize($path);
        $modifiedAt = @filemtime($path);

        return $size === false || $modifiedAt === false ? null : new SourcePin($contentHash, $size, $modifiedAt);
    }
}
