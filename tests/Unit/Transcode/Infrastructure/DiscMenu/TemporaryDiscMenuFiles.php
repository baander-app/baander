<?php

declare(strict_types=1);

namespace App\Tests\Unit\Transcode\Infrastructure\DiscMenu;

use App\Shared\Domain\Model\Uuid;
use App\Transcode\Application\Port\DiscMenuFilesInterface;
use LogicException;
use RuntimeException;
use Symfony\Component\Filesystem\Filesystem;

final class TemporaryDiscMenuFiles implements DiscMenuFilesInterface
{
    /** @var list<string> */
    public array $removed = [];

    /** @var list<int> the removals, counted from one, that fail after they are recorded */
    public array $failingRemovals = [];

    public function __construct(public readonly string $root)
    {
    }

    public function directory(Uuid $sessionId): string
    {
        $directory = $this->root . '/' . $sessionId->toString();
        if (!is_dir($directory)) {
            mkdir($directory, 0700, true);
        }

        return $directory;
    }

    public function cellPath(Uuid $sessionId, int $cell): string
    {
        return $this->directory($sessionId) . '/cell-' . $cell . '.mpg';
    }

    public function presentationPath(Uuid $sessionId, int $sequence): string
    {
        return $this->directory($sessionId) . '/presentation-' . $sequence . '.mp4';
    }

    public function overlayPath(Uuid $sessionId, int $revision): string
    {
        return $this->directory($sessionId) . '/overlay-' . $revision . '.png';
    }

    public function actionOverlayPath(Uuid $sessionId, int $revision): string
    {
        return $this->directory($sessionId) . '/action-' . $revision . '.png';
    }

    public function scratchDirectory(Uuid $sessionId): string
    {
        $directory = $this->root . '/scratch-' . $sessionId->toString();
        if (!is_dir($directory)) {
            mkdir($directory, 0700, true);
        }

        return $directory;
    }

    public function remove(Uuid $sessionId): void
    {
        $this->removed[] = $sessionId->toString();
        if (in_array(count($this->removed), $this->failingRemovals, true)) {
            throw new RuntimeException('The disc menu files of the session could not be removed.');
        }
        new Filesystem()->remove([$this->root . '/' . $sessionId->toString(), $this->root . '/scratch-' . $sessionId->toString()]);
    }

    public function sessionIds(): array
    {
        throw new LogicException('A disc menu worker never lists the sessions on disk.');
    }

    public function bytes(Uuid $sessionId): int
    {
        throw new LogicException('A disc menu worker never measures a session.');
    }
}
