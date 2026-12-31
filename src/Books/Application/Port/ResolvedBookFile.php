<?php

declare(strict_types=1);

namespace App\Books\Application\Port;

use App\Books\Domain\ValueObject\BookCondition;
use App\Books\Domain\ValueObject\BookLayout;
use App\Shared\Domain\Model\Uuid;
use Symfony\Component\DependencyInjection\Attribute\Exclude;

/** The file that stands for a book. */
#[Exclude]
final readonly class ResolvedBookFile
{
    /**
     * @param string  $relativePath below the folder of the library
     * @param string  $hash         of the content that the last scan found, which the import may not have read yet
     * @param int     $size         in bytes, from the same scan
     * @param int     $modifiedAt   in epoch seconds, from the same scan
     * @param string  $readHash     of the content that the import read
     * @param ?string $numbering    names the count of its places; null unless the file is readable
     * @param int     $rules        the version of the rules by which its text was read
     */
    public function __construct(
        public Uuid $id,
        public Uuid $libraryId,
        public string $path,
        public string $relativePath,
        public string $hash,
        public int $size,
        public int $modifiedAt,
        public string $readHash,
        public BookCondition $condition,
        public BookLayout $layout,
        public ?string $numbering,
        public int $rules,
    ) {
    }

    /**
     * Names what clients get of the file: its text with the places in it, and the files prepared from it. The
     * library is part of it because the hash is a 64-bit xxh3: whoever writes to one library can give a file the
     * hash of a file in another, and no library may show what was prepared from another one's file.
     *
     * @return ?string 16 hex digits; null unless the file is readable
     */
    public function revision(): ?string
    {
        return $this->condition === BookCondition::Readable
            ? substr(hash('sha256', $this->libraryId->toString() . ':' . $this->readHash . ':' . $this->rules), 0, 16)
            : null;
    }
}
