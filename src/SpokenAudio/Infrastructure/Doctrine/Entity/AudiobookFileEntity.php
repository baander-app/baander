<?php

declare(strict_types=1);

namespace App\SpokenAudio\Infrastructure\Doctrine\Entity;

use App\Shared\Domain\Model\Uuid;
use App\SpokenAudio\Domain\Model\AudiobookFile;
use DateTimeImmutable;
use Doctrine\ORM\Mapping as ORM;

/** The foreign keys to audiobooks and libraries are declared by SpokenAudioForeignKeys. */
#[ORM\Entity(readOnly: true)]
#[ORM\Table(name: 'audiobook_files')]
#[ORM\UniqueConstraint(name: 'uniq_audiobook_files_public_id', columns: ['public_id'])]
#[ORM\UniqueConstraint(name: 'uniq_audiobook_files_library_id_path', columns: ['library_id', 'path'])]
#[ORM\Index(name: 'idx_audiobook_files_book_id', columns: ['book_id'])]
#[ORM\Index(name: 'idx_audiobook_files_library_id_hash', columns: ['library_id', 'hash'])]
#[ORM\Index(name: 'idx_audiobook_files_library_id_audio_hash', columns: ['library_id', 'audio_hash'])]
#[ORM\Index(name: 'idx_audiobook_files_library_id_import_folder', columns: ['library_id', 'import_folder'])]
class AudiobookFileEntity
{
    #[ORM\Id]
    #[ORM\Column(type: 'uuid')]
    #[ORM\GeneratedValue(strategy: 'NONE')]
    private Uuid $id;

    #[ORM\Column(type: 'text')]
    private string $publicId;

    #[ORM\Column(type: 'uuid')]
    private Uuid $bookId;

    #[ORM\Column(type: 'uuid')]
    private Uuid $libraryId;

    /** Null when another file took its path, and where its contents went is not known. */
    #[ORM\Column(type: 'text', nullable: true)]
    private ?string $path;

    #[ORM\Column(type: 'text')]
    private string $relativePath;

    #[ORM\Column(type: 'text', nullable: true)]
    private ?string $importFolder;

    #[ORM\Column(type: 'text')]
    private string $hash;

    #[ORM\Column(type: 'text', nullable: true)]
    private ?string $audioHash;

    #[ORM\Column(type: 'bigint')]
    private int $size;

    #[ORM\Column(type: 'text')]
    private string $condition;

    #[ORM\Column(type: 'bigint')]
    private int $lengthMs;

    #[ORM\Column(type: 'text', nullable: true)]
    private ?string $codec;

    #[ORM\Column(type: 'smallint', nullable: true)]
    private ?int $streamIndex;

    #[ORM\Column(type: 'smallint', nullable: true)]
    private ?int $channels;

    #[ORM\Column(type: 'boolean')]
    private bool $hasCover;

    /** @var array<string, mixed> */
    #[ORM\Column(type: 'json', options: ['jsonb' => true])]
    private array $tags;

    #[ORM\Column(type: 'boolean')]
    private bool $placed;

    #[ORM\Column(type: 'integer', nullable: true)]
    private ?int $position;

    #[ORM\Column(type: 'datetime_immutable')]
    private DateTimeImmutable $createdAt;

    #[ORM\Column(type: 'datetime_immutable')]
    private DateTimeImmutable $updatedAt;

    public function __construct(AudiobookFile $file)
    {
        $state = $file->getState();
        $this->id = $state->id;
        $this->publicId = $state->publicId->toString();
        $this->bookId = $state->bookId;
        $this->libraryId = $state->libraryId;
        $this->path = $state->path;
        $this->relativePath = $state->relativePath;
        $this->importFolder = $file->getImportFolder();
        $this->hash = $state->hash;
        $this->audioHash = $state->contents->audioHash;
        $this->size = $state->size;
        $this->condition = $state->contents->condition->value;
        $this->lengthMs = $state->contents->length;
        $this->codec = $state->contents->codec;
        $this->streamIndex = $state->contents->streamIndex;
        $this->channels = $state->contents->channels;
        $this->hasCover = $state->contents->hasCover;
        $this->tags = $state->contents->tags->toArray();
        $this->placed = $state->placed;
        $this->position = $state->position;
        $this->createdAt = $state->createdAt;
        $this->updatedAt = $state->updatedAt;
    }
}
