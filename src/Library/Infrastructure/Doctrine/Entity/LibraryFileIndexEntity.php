<?php

declare(strict_types=1);

namespace App\Library\Infrastructure\Doctrine\Entity;

use App\Shared\Domain\Model\Uuid;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Table(name: 'library_file_index')]
#[ORM\UniqueConstraint(name: 'uniq_library_file_index_library_id_path', columns: ['library_id', 'path'])]
class LibraryFileIndexEntity
{
    public function __construct(
        #[ORM\Id]
        #[ORM\Column(type: 'uuid')]
        #[ORM\GeneratedValue(strategy: 'NONE')]
        private Uuid $id,

        #[ORM\Column(type: 'uuid')]
        private Uuid $libraryId,

        #[ORM\Column(type: 'text')]
        private string $path,

        #[ORM\Column(type: 'text')]
        private string $hash,

        /** Bytes; video files pass 2 GiB. */
        #[ORM\Column(type: 'bigint')]
        private int $size,

        #[ORM\Column(type: 'text')]
        private string $extension,

        /** The file system's modification time in epoch seconds, as filemtime() reports it. */
        #[ORM\Column(type: 'bigint')]
        private int $modifiedAt,

        #[ORM\Column(type: 'datetime_immutable')]
        private \DateTimeImmutable $discoveredAt,

        #[ORM\Column(type: 'boolean', options: ['default' => true])]
        private bool $available = true,

        /** From when on a scan publishes the file again although its content is unchanged; null once an import of it succeeded or several failed. */
        #[ORM\Column(type: 'datetime_immutable', nullable: true)]
        private ?\DateTimeImmutable $importDueAt = null,

        /** The imports of this content that failed for good. */
        #[ORM\Column(type: 'smallint', options: ['default' => 0])]
        private int $failedImports = 0,
    ) {
    }

    public function getId(): Uuid { return $this->id; }
    public function getLibraryId(): Uuid { return $this->libraryId; }
    public function getPath(): string { return $this->path; }
    public function getHash(): string { return $this->hash; }
    public function getSize(): int { return $this->size; }
    public function getExtension(): string { return $this->extension; }
    public function getModifiedAt(): int { return $this->modifiedAt; }
    public function getDiscoveredAt(): \DateTimeImmutable { return $this->discoveredAt; }
    public function isAvailable(): bool { return $this->available; }
    public function getImportDueAt(): ?\DateTimeImmutable { return $this->importDueAt; }
    public function getFailedImports(): int { return $this->failedImports; }

    public function setHash(string $hash): void { $this->hash = $hash; }
    public function setSize(int $size): void { $this->size = $size; }
    public function setModifiedAt(int $modifiedAt): void { $this->modifiedAt = $modifiedAt; }
    public function setDiscoveredAt(\DateTimeImmutable $discoveredAt): void { $this->discoveredAt = $discoveredAt; }
}
