<?php

declare(strict_types=1);

namespace App\Transcode\Infrastructure\Storage;

use App\Shared\Domain\Model\Uuid;
use App\Transcode\Application\Port\DiscMenuFilesInterface;
use InvalidArgumentException;

/**
 * One directory per session below `disc-menus/` in the converted-media storage, and one private
 * scratch directory per session below `disc-menu-scratch/`, which the web tier never serves.
 */
final readonly class DiscMenuFiles implements DiscMenuFilesInterface
{
    /** Storage-root child that holds the session directories. Video directories are UUIDs, so this name cannot collide. */
    public const string DIRECTORY = 'disc-menus';
    public const string SCRATCH_DIRECTORY = 'disc-menu-scratch';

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

    public function scratchDirectory(Uuid $sessionId): string
    {
        $directory = $this->scratchPath($sessionId);
        if (!is_dir($directory) && !mkdir($directory, 0700, true) && !is_dir($directory)) {
            throw new \RuntimeException('The disc menu scratch directory could not be created.');
        }
        // The runtime refuses a scratch that grants group or others any access.
        if (!chmod($directory, 0700)) {
            throw new \RuntimeException('The disc menu scratch directory could not be made private.');
        }

        return $directory;
    }

    /** @throws WorkerOwnedTreeRemovalException for the first directory that stayed, after both were tried */
    public function remove(Uuid $sessionId): void
    {
        $failure = null;
        foreach ($this->sessionDirectories($sessionId) as $directory) {
            try {
                WorkerOwnedTree::remove($directory);
            } catch (WorkerOwnedTreeRemovalException $stayed) {
                $failure ??= $stayed;
            }
        }
        if ($failure !== null) {
            throw $failure;
        }
    }

    public function sessionIds(): array
    {
        $ids = [];
        foreach ([self::DIRECTORY, self::SCRATCH_DIRECTORY] as $root) {
            foreach (self::childDirectories(rtrim($this->basePath, '/') . '/' . $root) as $name) {
                try {
                    $ids[$name] ??= Uuid::fromString($name);
                } catch (InvalidArgumentException) {
                    // Every session directory is named by its session ID; anything else is not ours.
                }
            }
        }

        return array_values($ids);
    }

    public function bytes(Uuid $sessionId): int
    {
        return array_sum(array_map(WorkerOwnedTree::fileBytes(...), $this->sessionDirectories($sessionId)));
    }

    private function sessionDirectory(Uuid $sessionId): string
    {
        return rtrim($this->basePath, '/') . '/' . self::DIRECTORY . '/' . $sessionId->toString();
    }

    private function scratchPath(Uuid $sessionId): string
    {
        return rtrim($this->basePath, '/') . '/' . self::SCRATCH_DIRECTORY . '/' . $sessionId->toString();
    }

    /** @return list<string> the session directory and its scratch */
    private function sessionDirectories(Uuid $sessionId): array
    {
        return [$this->sessionDirectory($sessionId), $this->scratchPath($sessionId)];
    }

    /** @return list<string> names of the real directories directly below the root, none when it is missing */
    private static function childDirectories(string $root): array
    {
        if (!is_dir($root) || is_link($root)) {
            return [];
        }
        $names = array_diff(scandir($root) ?: [], ['.', '..']);

        return array_values(array_filter(
            $names,
            static fn (string $name): bool => is_dir($root . '/' . $name) && !is_link($root . '/' . $name),
        ));
    }

    private function file(Uuid $sessionId, string $kind, int $number, string $extension): string
    {
        if ($number < 1) {
            throw new InvalidArgumentException('Disc menu file numbers are positive.');
        }

        return sprintf('%s/%s-%d.%s', $this->sessionDirectory($sessionId), $kind, $number, $extension);
    }
}
