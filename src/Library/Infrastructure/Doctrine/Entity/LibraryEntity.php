<?php

declare(strict_types=1);

namespace App\Library\Infrastructure\Doctrine\Entity;

use App\Shared\Domain\Model\Uuid;
use App\Shared\Domain\Model\PublicId;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Table(name: 'libraries')]
#[ORM\UniqueConstraint(name: 'uniq_libraries_public_id', columns: ['public_id'])]
#[ORM\UniqueConstraint(name: 'uniq_libraries_slug', columns: ['slug'])]
#[ORM\UniqueConstraint(name: 'uniq_libraries_claim_id', columns: ['claim_id'])]
class LibraryEntity
{
    #[ORM\Id]
    #[ORM\Column(type: 'uuid')]
    #[ORM\GeneratedValue(strategy: 'NONE')]
    private Uuid $id;

    #[ORM\Column(type: 'text')]
    private string $publicId;

    #[ORM\Column(type: 'text')]
    private string $name;

    #[ORM\Column(type: 'text')]
    private string $slug;

    #[ORM\Column(type: 'text')]
    private string $path;

    #[ORM\Column(type: 'text')]
    private string $type;

    #[ORM\Column(type: 'text', options: ['default' => 'local'])]
    private string $filesystemType;

    #[ORM\Column(type: 'integer', options: ['default' => 0])]
    private int $sortOrder = 0;

    #[ORM\Column(type: 'boolean', options: ['default' => false])]
    private bool $introAnalysisEnabled = false;

    #[ORM\Column(type: 'boolean', options: ['default' => false])]
    private bool $kept;

    #[ORM\Column(type: 'datetime_immutable', nullable: true)]
    private ?\DateTimeImmutable $lastScan = null;

    #[ORM\Column(type: 'datetime_immutable')]
    private \DateTimeImmutable $createdAt;

    #[ORM\Column(type: 'text', nullable: true)]
    private ?string $scanStatus = null;

    /**
     * The token of the scan or delete with files that holds the library's claim. The claim
     * columns are written only by LibraryRepository's claim statements, never by a flush.
     */
    #[ORM\Column(type: 'uuid', nullable: true)]
    private ?Uuid $claimId = null;

    /** What holds the claim: `scan`, while the status is `scanning`, or `delete`. */
    #[ORM\Column(type: 'text', nullable: true)]
    private ?string $claimKind = null;

    /** When the claim lapses unless its holder renews it; a lapsed claim may be taken over. */
    #[ORM\Column(type: 'datetime_immutable', nullable: true)]
    private ?\DateTimeImmutable $claimExpiresAt = null;

    #[ORM\Column(type: 'datetime_immutable')]
    private \DateTimeImmutable $updatedAt;

    public function __construct(
        string $name,
        string $slug,
        string $path,
        string $type,
        string $filesystemType,
        int $sortOrder = 0,
        ?Uuid $id = null,
        ?PublicId $publicId = null,
        bool $kept = false,
    ) {
        $this->id = $id ?? new Uuid();
        $this->publicId = ($publicId ?? new PublicId())->toString();
        $this->name = $name;
        $this->slug = $slug;
        $this->path = $path;
        $this->type = $type;
        $this->filesystemType = $filesystemType;
        $this->sortOrder = $sortOrder;
        $this->kept = $kept;
        $this->createdAt = new \DateTimeImmutable();
        $this->updatedAt = new \DateTimeImmutable();
    }

    public function isIntroAnalysisEnabled(): bool
    {
        return $this->introAnalysisEnabled;
    }

    public function setIntroAnalysisEnabled(bool $enabled): void
    {
        $this->introAnalysisEnabled = $enabled;
    }

    public function isKept(): bool
    {
        return $this->kept;
    }

    public function getPublicId(): PublicId { return new PublicId($this->publicId); }

    public function getId(): Uuid
    {
        return $this->id;
    }

    public function getName(): string
    {
        return $this->name;
    }

    public function setName(string $name): void
    {
        $this->name = $name;
        $this->updatedAt = new \DateTimeImmutable();
    }

    public function getSlug(): string
    {
        return $this->slug;
    }

    public function setSlug(string $slug): void
    {
        $this->slug = $slug;
        $this->updatedAt = new \DateTimeImmutable();
    }

    public function getPath(): string
    {
        return $this->path;
    }

    public function setPath(string $path): void
    {
        $this->path = $path;
        $this->updatedAt = new \DateTimeImmutable();
    }

    public function getType(): string
    {
        return $this->type;
    }

    public function setType(string $type): void
    {
        $this->type = $type;
        $this->updatedAt = new \DateTimeImmutable();
    }

    public function getFilesystemType(): string
    {
        return $this->filesystemType;
    }

    public function setFilesystemType(string $filesystemType): void
    {
        $this->filesystemType = $filesystemType;
        $this->updatedAt = new \DateTimeImmutable();
    }

    public function getSortOrder(): int
    {
        return $this->sortOrder;
    }

    public function setSortOrder(int $sortOrder): void
    {
        $this->sortOrder = $sortOrder;
        $this->updatedAt = new \DateTimeImmutable();
    }

    public function getLastScan(): ?\DateTimeImmutable
    {
        return $this->lastScan;
    }

    public function getScanStatus(): ?string
    {
        return $this->scanStatus;
    }

    public function getClaimKind(): ?string
    {
        return $this->claimKind;
    }

    public function getClaimExpiresAt(): ?\DateTimeImmutable
    {
        return $this->claimExpiresAt;
    }

    public function getCreatedAt(): \DateTimeImmutable
    {
        return $this->createdAt;
    }

    public function getUpdatedAt(): \DateTimeImmutable
    {
        return $this->updatedAt;
    }
}
