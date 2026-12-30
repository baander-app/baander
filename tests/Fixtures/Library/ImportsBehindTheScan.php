<?php

declare(strict_types=1);

namespace App\Tests\Fixtures\Library;

use App\Library\Application\Message\DiscoveredFile;
use App\Library\Application\Message\FilesDiscovered;
use App\Library\Domain\Model\Library;
use App\Shared\Application\Port\JobCancellationCheckpointInterface;
use Closure;

/** The checkpoint of a scan that imports what one folder published before the scan goes on to the next one. */
final class ImportsBehindTheScan implements JobCancellationCheckpointInterface
{
    /** @var list<FilesDiscovered> */
    private array $messages = [];

    /** @param Closure(FilesDiscovered): void $import */
    public function __construct(private readonly Library $library, private readonly Closure $import)
    {
    }

    /** @param array<DiscoveredFile> $files */
    public function publish(string $directory, array $files): void
    {
        $this->messages[] = new FilesDiscovered($this->library->getId(), $this->library->getType()->value, $directory, $files);
    }

    public function check(): void
    {
        while (($message = array_shift($this->messages)) !== null) {
            ($this->import)($message);
        }
    }
}
