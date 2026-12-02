<?php

declare(strict_types=1);

namespace App\Transcode\Infrastructure\Storage;

use App\Shared\Domain\Model\Uuid;
use App\Transcode\Application\Port\DiscMenuFilesInterface;
use InvalidArgumentException;
use Symfony\Component\Filesystem\Filesystem;

/** One directory per session below `disc-menus/` in the converted-media storage. */
final readonly class DiscMenuFiles implements DiscMenuFilesInterface
{
    /** Storage-root child that holds the session directories. Video directories are UUIDs, so this name cannot collide. */
    public const string DIRECTORY = 'disc-menus';

    public function __construct(private string $basePath)
    {
    }

    public function directory(Uuid $sessionId): string
    {
        $directory = $this->sessionDirectory($sessionId);
        if (!is_dir($directory) && !mkdir($directory, 0750, true) && !is_dir($directory)) {
            throw new \RuntimeException('The disc menu session directory could not be created.');
        }

        return $directory;
    }

    public function cellPath(Uuid $sessionId, int $cell): string
    {
        return $this->file($sessionId, 'cell', $cell, 'mpg');
    }

    public function presentationPath(Uuid $sessionId, int $sequence): string
    {
        return $this->file($sessionId, 'presentation', $sequence, 'mp4');
    }

    public function overlayPath(Uuid $sessionId, int $revision): string
    {
        return $this->file($sessionId, 'overlay', $revision, 'png');
    }

    public function actionOverlayPath(Uuid $sessionId, int $revision): string
    {
        return $this->file($sessionId, 'action', $revision, 'png');
    }

    public function remove(Uuid $sessionId): void
    {
        new Filesystem()->remove($this->sessionDirectory($sessionId));
    }

    private function sessionDirectory(Uuid $sessionId): string
    {
        return rtrim($this->basePath, '/') . '/' . self::DIRECTORY . '/' . $sessionId->toString();
    }

    private function file(Uuid $sessionId, string $kind, int $number, string $extension): string
    {
        if ($number < 1) {
            throw new InvalidArgumentException('Disc menu file numbers are positive.');
        }

        return sprintf('%s/%s-%d.%s', $this->sessionDirectory($sessionId), $kind, $number, $extension);
    }
}
