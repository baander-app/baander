<?php

declare(strict_types=1);

namespace App\Tests\Fixtures\Library;

use App\Library\Application\Exception\KeptLibraryFolderException;
use App\Library\Application\Port\KeptLibraryFoldersInterface;
use App\Library\Domain\ValueObject\LibraryPath;
use App\Shared\Domain\Model\PublicId;
use Closure;

/** The folders of kept libraries without a disk. */
final class InMemoryKeptLibraryFolders implements KeptLibraryFoldersInterface
{
    public const string ROOT = '/srv/baander/storage/podcasts';

    /** @var array<string, PublicId> */
    private array $folders = [];

    /** @var array<string, true> folders that the storage does not let go */
    public array $stuck = [];

    public bool $writable = true;

    /** @param (Closure(string): void)|null $record is called with each change */
    public function __construct(private readonly ?Closure $record = null)
    {
    }

    public function root(): LibraryPath
    {
        return new LibraryPath(self::ROOT);
    }

    public function make(PublicId $library): void
    {
        if (!$this->writable) {
            throw KeptLibraryFolderException::notMade(self::ROOT . '/' . $library->toString());
        }
        $this->record('make');
        $this->folders[$library->toString()] = $library;
    }

    public function all(): array
    {
        return array_values($this->folders);
    }

    public function remove(PublicId $library): void
    {
        if (isset($this->stuck[$library->toString()])) {
            throw KeptLibraryFolderException::notDeleted(self::ROOT . '/' . $library->toString());
        }
        $this->record('remove');
        unset($this->folders[$library->toString()]);
    }

    private function record(string $change): void
    {
        if ($this->record !== null) {
            ($this->record)($change);
        }
    }
}
