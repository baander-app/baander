<?php

declare(strict_types=1);

namespace App\Library\Infrastructure\Doctrine\Entity;

use App\Library\Application\DTO\DiscCandidateKind;
use App\Shared\Domain\Model\Uuid;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Table(name: 'library_disc_backups')]
#[ORM\UniqueConstraint(name: 'uniq_library_disc_backups_library_id_relative_path', columns: ['library_id', 'relative_path'])]
class DiscBackupEntity
{
    public function __construct(
        #[ORM\Id]
        #[ORM\Column(type: 'uuid')]
        #[ORM\GeneratedValue(strategy: 'NONE')]
        private Uuid $id,

        #[ORM\ManyToOne(targetEntity: LibraryEntity::class)]
        #[ORM\JoinColumn(name: 'library_id', nullable: false, onDelete: 'CASCADE')]
        private LibraryEntity $library,

        #[ORM\Column(type: 'text')]
        private string $relativePath,

        #[ORM\Column(type: 'text', enumType: DiscCandidateKind::class)]
        private DiscCandidateKind $candidateKind,

        #[ORM\Column(type: 'boolean', options: ['default' => true])]
        private bool $observedPresent = true,

        /** @var array<string, mixed>|null */
        #[ORM\Column(type: 'jsonb', nullable: true)]
        private ?array $probeMetadata = null,
    ) {
    }

    public function getRelativePath(): string
    {
        return $this->relativePath;
    }

    /** @param array<string, mixed>|null $probeMetadata */
    public function observe(?DiscCandidateKind $kind, ?array $probeMetadata = null): void
    {
        $this->observedPresent = $kind !== null;
        $this->probeMetadata = $kind === null ? null : $probeMetadata;
        if ($kind !== null) {
            $this->candidateKind = $kind;
        }
    }
}
