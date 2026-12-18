<?php

declare(strict_types=1);

namespace App\Media\Application\Service;

use App\Media\Application\Command\GenerateImageDerivativeCommand;
use App\Media\Application\Port\StoragePortInterface;
use App\Media\Domain\Model\Image;
use App\Media\Domain\ReadModel\ImageReadView;
use Symfony\Component\Messenger\MessageBusInterface;

/** Resolves the bytes to serve for an image, scheduling a missing WebP derivative. */
final readonly class ImageDelivery
{
    /** Media types served with their stored type; any other recorded type is served as a download. */
    private const array SERVED_TYPES = ['image/jpeg', 'image/png', 'image/webp', 'image/gif'];

    public function __construct(
        private readonly StoragePortInterface $storage,
        private readonly MessageBusInterface $commandBus,
    ) {
    }

    /**
     * @return array{path:string, contentType:string, downloadName:?string}|null
     */
    public function resolve(Image|ImageReadView $image, ?string $preset): ?array
    {
        try {
            $sourceFullPath = $this->storage->resolve($image->getPath());
        } catch (\RuntimeException) {
            return null;
        }
        if (!file_exists($sourceFullPath)) {
            return null;
        }

        $fullPath = $sourceFullPath;
        $extension = $image->getExtension();
        $sourcePath = $image->getPath();
        $sourceDirectory = pathinfo($sourcePath, PATHINFO_DIRNAME);
        $sourceName = pathinfo($sourcePath, PATHINFO_FILENAME);
        $derivedBasePath = ($sourceDirectory === '.' ? '' : $sourceDirectory . '/') . $sourceName;

        if ($preset !== null && in_array($preset, ['thumb', 'small', 'medium', 'large'], true)) {
            $presetPath = $this->resolveDerivedPath($derivedBasePath . '_' . $preset . '.webp');
            if ($presetPath !== null && file_exists($presetPath)) {
                $fullPath = $presetPath;
            } elseif ($presetPath !== null) {
                $this->commandBus->dispatch(new GenerateImageDerivativeCommand($sourcePath, $preset));
            }
        } elseif (!in_array($extension, ['webp', 'gif'], true)) {
            // Unconditional WebP conversion for non-WebP, non-GIF sources.
            $webpPath = $this->resolveDerivedPath($derivedBasePath . '.webp');
            if ($webpPath !== null && file_exists($webpPath)) {
                $fullPath = $webpPath;
            } elseif ($webpPath !== null) {
                $this->commandBus->dispatch(new GenerateImageDerivativeCommand($sourcePath));
            }
        }

        $servedType = $fullPath === $sourceFullPath ? $image->getMimeType() : 'image/webp';
        $contentType = in_array($servedType, self::SERVED_TYPES, true) ? $servedType : 'application/octet-stream';

        return [
            'path' => $fullPath,
            'contentType' => $contentType,
            'downloadName' => $contentType === 'application/octet-stream' ? basename($fullPath) : null,
        ];
    }

    private function resolveDerivedPath(string $relativePath): ?string
    {
        try {
            return $this->storage->resolve($relativePath);
        } catch (\RuntimeException) {
            return null;
        }
    }
}
