<?php

declare(strict_types=1);

namespace App\Playlist\Application\Command;

use App\Shared\Domain\Model\Uuid;
use App\Shared\Domain\ValueObject\LibraryReadScope;

final readonly class CreatePlaylistCommand
{
    /**
     * @param array<array-key, mixed> $smartRules
     * @param list<Uuid>              $songIds    songs the playlist starts with, in order; those the scope does not show stay out
     * @param ?LibraryReadScope       $scope      what the owner sees, required with songs
     */
    public function __construct(
        private string $name,
        private Uuid $userId,
        private ?string $description = null,
        private bool $isPublic = false,
        private bool $isCollaborative = false,
        private bool $isSmart = false,
        private array $smartRules = [],
        private array $songIds = [],
        private ?LibraryReadScope $scope = null,
    ) {
        if ($songIds !== [] && $scope === null) {
            throw new \InvalidArgumentException('A playlist created with songs needs the scope that decides which of them its owner sees.');
        }
    }

    public function getName(): string
    {
        return $this->name;
    }

    public function getUserId(): Uuid
    {
        return $this->userId;
    }

    public function getDescription(): ?string
    {
        return $this->description;
    }

    public function isPublic(): bool
    {
        return $this->isPublic;
    }

    public function isCollaborative(): bool
    {
        return $this->isCollaborative;
    }

    public function isSmart(): bool
    {
        return $this->isSmart;
    }

    /** @return array<array-key, mixed> */
    public function getSmartRules(): array
    {
        return $this->smartRules;
    }

    /** @return list<Uuid> */
    public function getSongIds(): array
    {
        return $this->songIds;
    }

    public function getScope(): ?LibraryReadScope
    {
        return $this->scope;
    }
}
